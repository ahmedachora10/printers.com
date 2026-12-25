<?php

namespace App\Http\Controllers;

use App\Actions\Report\ResolveReportScope;
use App\Enums\Roles;
use App\Exports\AgentCommissionReportExport;
use App\Http\Requests\Report\AgentCommissionReportFilterRequest;
use App\Models\Agent;
use App\Models\AgentCommissionEntry;
use App\Models\Branch;
use App\Models\ProductInvoice;
use App\Models\ServiceInvoice;
use App\Models\User;
use App\Support\IdList;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * What each agent earned, for the people who owe it to them — the branch admin (task 189 took the
 * accountant out). The agent portal answers the same question for the agent; this is the other side
 * of that counter.
 *
 * Task 217: read from the agent's ledger (AgentCommissionEntry) as the agent payout reads it: every
 * amount in the month it was collected — an October invoice settled in November is in November, and
 * a partial one for the value of each payment — with sales and discount in the same ratio. Stamped
 * entries are the paid ones.
 */
class AgentCommissionReportController extends Controller
{
    public function index(AgentCommissionReportFilterRequest $request, ResolveReportScope $resolveScope): Response
    {
        $scope = $this->scope($request, $resolveScope);
        $perInvoice = AgentCommissionEntry::perInvoice($this->entries($scope));
        $rows = $this->agentRows($perInvoice);

        return Inertia::render('reports/agent-commissions/index', [
            'rows' => $rows,
            'lines' => $this->detailLines($perInvoice),
            'totals' => [
                'agentCount' => $rows->count(),
                'invoiceCount' => (int) $rows->sum('invoiceCount'),
                'sales' => round((float) $rows->sum('sales'), 2),
                'discount' => round((float) $rows->sum('discount'), 2),
                'rebate' => round((float) $rows->sum('rebate'), 2),
                'lineCommission' => round((float) $rows->sum('lineCommission'), 2),
                'productLineCommission' => round((float) $rows->sum('productLineCommission'), 2),
                'due' => round((float) $rows->sum('due'), 2),
                'paid' => round((float) $rows->sum('paid'), 2),
                'outstanding' => round((float) $rows->sum('outstanding'), 2),
            ],
            'filters' => [
                'from' => $scope['from']->toDateString(),
                'to' => $scope['to']->toDateString(),
                'agent' => implode(',', $scope['agentIds']) ?: null,
                'user' => implode(',', $scope['userIds']) ?: null,
                // Task 233: more than one branch — ?branch=3,7.
                'branch' => $scope['isSuper'] && $scope['branchIds'] ? implode(',', $scope['branchIds']) : null,
            ],
            'defaultDate' => now()->toDateString(),
            'agents' => $this->agentOptions($scope),
            'employees' => User::invoiceRaiserOptions($scope['branchIds']),
            'branches' => $scope['isSuper']
                ? Branch::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                : [],
            'isSuperAdmin' => $scope['isSuper'],
        ]);
    }

    public function export(AgentCommissionReportFilterRequest $request, ResolveReportScope $resolveScope): BinaryFileResponse|HttpResponse
    {
        $scope = $this->scope($request, $resolveScope);

        return Excel::download(
            new AgentCommissionReportExport($this->agentRows(AgentCommissionEntry::perInvoice($this->entries($scope)))),
            'agent-commissions-'.now()->format('Y-m-d').'.xlsx',
        );
    }

    /**
     * Report scope: the shared branch/date resolution plus the agent and employee pickers.
     * Employees have no business here — this is other people's money.
     *
     * The employee is the invoice's creator (Task 179). One from another branch needs no check: the
     * branch condition already leaves nothing to match.
     *
     * Task 246: agent and employee are lists ("3,7"), empty = all.
     *
     * @return array{isSuper: bool, branchId: ?int, branchIds: list<int>, agentIds: list<int>, userIds: list<int>, from: Carbon, to: Carbon}
     */
    private function scope(AgentCommissionReportFilterRequest $request, ResolveReportScope $resolveScope): array
    {
        $role = $request->user()->roleName;

        abort_if($role === Roles::AGENT || $role?->isEmployee(), 403);

        return [
            ...$resolveScope->handle($request),
            'agentIds' => IdList::parse($request->input('agent')),
            'userIds' => IdList::parse($request->input('user')),
        ];
    }

    /**
     * One row per agent: their invoices' rows summed.
     *
     * @param  Collection<int, AgentCommissionEntry>  $perInvoice
     * @return Collection<int, array<string, mixed>>
     */
    private function agentRows(Collection $perInvoice): Collection
    {
        $productShares = $this->productLineShares($perInvoice);

        return $perInvoice->groupBy('agent_id')
            ->map(function (Collection $rows) use ($productShares) {
                $sum = fn (string $column) => round((float) $rows->sum($column), 2);
                // Client answers (question 5): the part of the line commissions belonging to
                // product lines.
                $productLineCommission = round((float) $rows->sum(fn (AgentCommissionEntry $e) => $e->invoice_type === ProductInvoice::class
                    ? (float) $e->line_commission
                    : (float) $e->line_commission * ($productShares[$e->invoice_id.'-'.$e->agent_id] ?? 0.0)), 2);
                $due = round($sum('rebate') + $sum('line_commission'), 2);

                return [
                    'agentId' => (int) $rows->first()->agent_id,
                    'agentName' => $rows->first()->agent?->name,
                    'invoiceCount' => $rows->count(),
                    'sales' => $sum('sales'),
                    'discount' => $sum('discount'),
                    'rebate' => $sum('rebate'),
                    'lineCommission' => $sum('line_commission'),
                    'productLineCommission' => $productLineCommission,
                    'due' => $due,
                    'paid' => $sum('paid'),
                    'outstanding' => round($due - $sum('paid'), 2),
                ];
            })
            ->sortBy('agentName')
            ->values();
    }

    /**
     * The agent's entries within the report scope. The employee owning the invoice (Task 179) is on
     * the invoice itself.
     *
     * @param  array<string, mixed>  $scope
     * @return Builder<AgentCommissionEntry>
     */
    private function entries(array $scope): Builder
    {
        return AgentCommissionEntry::query()
            ->whereBetween('earned_at', [$scope['from'], $scope['to']])
            ->when($scope['branchIds'], fn ($q) => $q->whereIn('branch_id', $scope['branchIds']))
            ->when($scope['agentIds'], fn ($q) => $q->whereIn('agent_id', $scope['agentIds']))
            ->when($scope['userIds'], fn ($q) => $q->whereHasMorph('invoice', [ServiceInvoice::class, ProductInvoice::class], fn ($q) => $q->whereIn('user_id', $scope['userIds'])));
    }

    /**
     * Invoice-level drill-down under each agent: which employee raised it, what
     * was sold, and the agent's share of it collected in the period.
     *
     * @param  Collection<int, AgentCommissionEntry>  $perInvoice
     * @return Collection<int, array<string, mixed>>
     */
    private function detailLines(Collection $perInvoice): Collection
    {
        return $perInvoice->map(fn (AgentCommissionEntry $row) => ['agentId' => (int) $row->agent_id, ...$row->invoiceRow()])->values();
    }

    /**
     * Agents selectable in the filter — those of the scoped branches.
     *
     * @param  array<string, mixed>  $scope
     * @return Collection<int, array{id: int, name: string}>
     */
    private function agentOptions(array $scope): Collection
    {
        return Agent::query()
            // Agents are picked by the branches they work with, not by the single
            // primary branch_id column.
            ->when($scope['branchIds'], fn ($q) => $q->forBranch($scope['branchIds']))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Agent $agent) => ['id' => $agent->id, 'name' => $agent->name])
            ->values();
    }

    /**
     * The product lines' share of the line commission of each (service invoice × agent): the entry
     * stores the sum on the invoice, and the lines say how much of it is for a service linked to a
     * product.
     *
     * @param  Collection<int, AgentCommissionEntry>  $perInvoice
     * @return array<string, float> keyed "invoiceId-agentId"
     */
    private function productLineShares(Collection $perInvoice): array
    {
        $invoiceIds = $perInvoice->where('invoice_type', ServiceInvoice::class)->pluck('invoice_id')->unique();

        if ($invoiceIds->isEmpty()) {
            return [];
        }

        return DB::table('service_invoice_line_agents as la')
            ->join('service_invoice_lines', 'service_invoice_lines.id', '=', 'la.service_invoice_line_id')
            ->join('branch_services', 'branch_services.id', '=', 'service_invoice_lines.branch_service_id')
            ->whereIn('service_invoice_lines.invoice_id', $invoiceIds)
            ->groupBy('service_invoice_lines.invoice_id', 'la.agent_id')
            ->havingRaw('SUM(la.commission_amount) > 0')
            ->get([
                'service_invoice_lines.invoice_id',
                'la.agent_id',
                DB::raw('SUM(la.commission_amount) as total_amount'),
                DB::raw('SUM(CASE WHEN branch_services.product_id IS NULL THEN 0 ELSE la.commission_amount END) as product_amount'),
            ])
            ->mapWithKeys(fn ($r) => [$r->invoice_id.'-'.$r->agent_id => (float) $r->product_amount / (float) $r->total_amount])
            ->all();
    }
}
