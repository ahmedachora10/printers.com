<?php

namespace App\Http\Controllers;

use App\Actions\Agent\GenerateAgentPaymentAction;
use App\Http\Requests\Agent\AgentPaymentFilterRequest;
use App\Http\Requests\Agent\StoreAgentPaymentRequest;
use App\Http\Resources\Agent\AgentPaymentResource;
use App\Models\Agent;
use App\Models\AgentCommissionEntry;
use App\Models\AgentPayment;
use App\Models\Branch;
use App\Notifications\AgentCommissionPaidNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class AgentPaymentController extends Controller
{
    public function index(AgentPaymentFilterRequest $request): Response
    {
        Gate::authorize('viewAny', AgentPayment::class);

        $branchId = auth()->user()->branchId ?? null;

        $isSuper = Auth::user()->roleName?->isSuperAdmin() ?? false;

        // تاسك 232: للبطاقة فلاترها (due_*) المستقلّة عن فلاتر السجلّ. بلا مدى =
        // الرصيد القائم؛ بمدى = مستحق الفترة، وهو ما تصرفه نافذة الدفع للفترة نفسها.
        // تاسك 245: فروع البطاقة قائمة (فارغة = الكل) للسوبر أدمن؛ غيره مثبَّت على فرعه.
        // والمناديب قائمة تقصر الصفوف دون أن تمسّ مدى البطاقة أو فروعها.
        $dueBranchIds = $branchId ? [$branchId] : ($isSuper ? $request->idList('due_branch') : []);
        $dueAgentIds = $request->idList('due_agents');
        $outstanding = $this->outstandingByAgentBranch($dueBranchIds, $request->input('due_from'), $request->input('due_to'));

        // One settlement row per (agent × branch): an agent may work with several
        // branches and each is paid separately, so a single merged figure would
        // invite settling one branch against another's total.
        $agents = Agent::query()
            ->when($dueBranchIds, fn ($q) => $q->forBranch($dueBranchIds))
            ->with('agentBranches:id,name')
            ->orderBy('name')
            ->get();

        $rows = $agents
            ->when($dueAgentIds, fn ($all) => $all->whereIn('id', $dueAgentIds))
            ->flatMap(fn (Agent $agent) => $agent->agentBranches
                ->when($dueBranchIds, fn ($branches) => $branches->whereIn('id', $dueBranchIds))
                ->map(fn (Branch $branch) => [
                    'id' => $agent->id,
                    'name' => $agent->name,
                    'isActive' => $agent->is_active,
                    'branchId' => $branch->id,
                    'branchName' => $branch->name,
                    'outstandingRebate' => round($outstanding[$agent->id.'-'.$branch->id]['rebate'] ?? 0, 2),
                    'outstandingInvoices' => $outstanding[$agent->id.'-'.$branch->id]['count'] ?? 0,
                ]))
            ->when($request->input('due_sort') === 'amount', fn ($rows) => $rows->sortByDesc('outstandingRebate'))
            ->values();

        // تاسك 57: المدى والمندوب والفرز تخصّ **سجل الدفعات** وحده. الاستعلام
        // نفسه يغذّي الإجماليات أدناه فلا يفترقان.
        // تاسك 164: المدى يصفّي على **الفترة المدفوع عنها** (تداخل الفترتين)
        // لا على يوم الصرف، والمندوب قائمة منسدلة بالـid لا بحثٌ بالاسم.
        $paymentsQuery = AgentPayment::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($request->date('from'), fn ($q, $from) => $q->where('period_end', '>=', $from->toDateString()))
            ->when($request->date('to'), fn ($q, $to) => $q->where('period_start', '<=', $to->toDateString()))
            ->when($request->integer('agent'), fn ($q, $agentId) => $q->where('agent_id', $agentId));

        // الإجماليات تُقرأ من نسخة من الاستعلام قبل التصفّح، فتصف **المدى كله**
        // لا الصفحة المعروضة.
        $totals = (clone $paymentsQuery)
            ->selectRaw('COUNT(*) as payments_count, COALESCE(SUM(total_rebate), 0) as paid_total')
            ->first();

        $payments = $paymentsQuery
            ->with(['agent:id,name', 'branch:id,name', 'paidBy:id,name'])
            ->orderBy($request->sortColumn(), $request->sortDirection())
            // فارز ثانوي ثابت: صفّان بنفس تاريخ الصرف كانا يتبادلان الترتيب بين
            // صفحة وأخرى فيتكرّر أحدهما ويسقط الآخر.
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        return Inertia::render('agent-payments/index', [
            'agents' => $rows,
            // خيارات فلتر المناديب (البطاقة وسجلّ الدفعات) قبل تصفية due_agents.
            'agentOptions' => $agents->map(fn (Agent $agent) => ['value' => (string) $agent->id, 'label' => $agent->name])->values(),
            // Resource collection => { data, links, meta } shape the page expects.
            'payments' => AgentPaymentResource::collection($payments),
            'paymentTotals' => [
                'paymentsCount' => (int) ($totals->payments_count ?? 0),
                'paidTotal' => round((float) ($totals->paid_total ?? 0), 2),
            ],
            'filters' => [
                'from' => $request->input('from'),
                'to' => $request->input('to'),
                'agent' => $request->input('agent'),
                'sort' => $request->sortColumn(),
                'dir' => $request->sortDirection(),
                'due_from' => $request->input('due_from'),
                'due_to' => $request->input('due_to'),
                'due_branch' => $isSuper ? $request->input('due_branch') : null,
                'due_agents' => $request->input('due_agents'),
                'due_sort' => $request->input('due_sort'),
            ],
            'branches' => $isSuper
                ? Branch::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                : null,
        ]);
    }

    public function store(StoreAgentPaymentRequest $request, GenerateAgentPaymentAction $action): RedirectResponse
    {
        Gate::authorize('create', AgentPayment::class);

        $agent = Agent::findOrFail((int) $request->validated('agent_id'));
        Gate::authorize('pay', $agent);

        $payment = $action->handle($request->validated());

        // Mirrors CommissionController::pay() — the payee learns of the payout.
        $agent->notify(new AgentCommissionPaidNotification($payment->load('branch')));

        return back(fallback: route('agent-payments.index'))->with('success', 'تم تسجيل دفعة العمولة بنجاح');
    }

    /**
     * Sum of unpaid rebate (and invoice count) per agent *per branch*, within
     * scope, keyed "agentId-branchId".
     *
     * The branch dimension is not cosmetic: each branch settles its own invoices,
     * so a figure merged across branches could never be paid in one run.
     *
     * المدى (تاسك 232) على `earned_at` بحدود GenerateAgentPaymentAction نفسها،
     * فالمعروض للفترة هو ما يُصرف لها.
     *
     * @param  list<int>  $branchIds  فارغة = كل الفروع (تاسك 245)
     * @return array<string, array{rebate: float, count: int}>
     */
    private function outstandingByAgentBranch(array $branchIds, ?string $from, ?string $to): array
    {
        // تاسك 217: غير المصروف من دفتر المندوب — ما حُصِّل من فواتيره، دفعةً دفعة.
        return AgentCommissionEntry::query()
            ->whereNull('agent_payment_id')
            ->when($branchIds, fn ($q) => $q->whereIn('branch_id', $branchIds))
            ->when($from, fn ($q) => $q->where('earned_at', '>=', $from.' 00:00:00'))
            ->when($to, fn ($q) => $q->where('earned_at', '<=', $to.' 23:59:59'))
            ->groupBy('agent_id', 'branch_id', 'invoice_type', 'invoice_id')
            ->selectRaw('agent_id, branch_id, SUM(rebate_amount + line_commission_amount) as rebate')
            ->get()
            ->filter(fn ($row) => round((float) $row->rebate, 2) != 0)
            ->groupBy(fn ($row) => $row->agent_id.'-'.$row->branch_id)
            ->map(fn ($rows) => ['rebate' => round((float) $rows->sum('rebate'), 2), 'count' => $rows->count()])
            ->filter(fn ($row) => $row['rebate'] > 0)
            ->all();
    }
}
