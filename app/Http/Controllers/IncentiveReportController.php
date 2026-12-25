<?php

namespace App\Http\Controllers;

use App\Actions\Incentive\ResolveIncentiveScope;
use App\Enums\IncentivePlanStatusEnum;
use App\Enums\Roles;
use App\Exports\IncentiveReportExport;
use App\Http\Requests\Report\IncentiveReportFilterRequest;
use App\Models\Branch;
use App\Models\EmployeeDeduction;
use App\Models\IncentivePlan;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Incentives and deductions report: what the employee was entitled to and paid, what was deducted,
 * and the net.
 *
 * Both items are read together because management reads them together on the payslip, and stored
 * separately because a deduction touches neither a paid bonus nor a `commission_ledger` row — both
 * immutable tables. So the net here is **a reading**, not a new entry.
 *
 * The bonus is computed from `IncentivePlan::bonusAmount()` rather than a parallel computation in
 * SQL: the "percentage of the target, not the achieved" rule (Task 73) has one home, and copying it
 * here would make the report disagree with what is actually paid whenever it changes. The data is
 * small and monthly, so aggregating in PHP costs nothing.
 *
 * The default range is **the current month**, not today like the other reports: a plan is a month
 * by nature, and a single day means nothing in it.
 */
class IncentiveReportController extends Controller
{
    public function index(IncentiveReportFilterRequest $request, ResolveIncentiveScope $resolveScope): Response
    {
        Gate::authorize('viewReport', IncentivePlan::class);

        $scope = $this->scope($request, $resolveScope);
        $plans = $this->plans($scope);
        $deductions = $this->deductions($scope);
        $summary = $this->summary($plans, $deductions, $scope['isSuper']);

        return Inertia::render('reports/incentives/index', [
            'summary' => $summary,
            'totals' => $this->totals($summary),
            'byReason' => $this->byReason($deductions),
            'plans' => $plans->map(fn (IncentivePlan $plan) => $this->planRow($plan))->values(),
            'deductions' => $deductions->map(fn (EmployeeDeduction $d) => $this->deductionRow($d))->values(),
            'filters' => [
                'from' => $scope['from']->toDateString(),
                'to' => $scope['to']->toDateString(),
                'branch' => $scope['isSuper'] && $scope['branchIds'] ? implode(',', $scope['branchIds']) : null,
                'employee' => implode(',', $scope['userIds']) ?: null,
                'status' => implode(',', $scope['statuses']) ?: null,
            ],
            'defaultFrom' => $this->defaultFrom()->toDateString(),
            'defaultTo' => $this->defaultTo()->toDateString(),
            'statuses' => array_map(
                fn (IncentivePlanStatusEnum $c) => ['value' => $c->value, 'label' => $c->label()],
                IncentivePlanStatusEnum::cases(),
            ),
            'employees' => $this->employeeOptions($scope),
            'branches' => $scope['isSuper']
                ? Branch::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                : [],
            'isSuperAdmin' => $scope['isSuper'],
        ]);
    }

    public function export(IncentiveReportFilterRequest $request, ResolveIncentiveScope $resolveScope): BinaryFileResponse|HttpResponse
    {
        Gate::authorize('viewReport', IncentivePlan::class);

        $scope = $this->scope($request, $resolveScope);
        $plans = $this->plans($scope);
        $deductions = $this->deductions($scope);

        return Excel::download(
            new IncentiveReportExport(
                $this->summary($plans, $deductions, $scope['isSuper']),
                $plans->map(fn (IncentivePlan $plan) => $this->planRow($plan))->values(),
                $deductions->map(fn (EmployeeDeduction $d) => $this->deductionRow($d))->values(),
                $scope['isSuper'],
            ),
            'incentives-report-'.now()->format('Y-m-d').'.xlsx',
        );
    }

    /**
     * @return array{isSuper: bool, branchId: ?int, branchIds: list<int>, userIds: list<int>, from: Carbon, to: Carbon, statuses: list<string>}
     */
    private function scope(IncentiveReportFilterRequest $request, ResolveIncentiveScope $resolveScope): array
    {
        /** @var array{isSuper: bool, branchId: ?int, branchIds: list<int>, userIds: list<int>, from: Carbon, to: Carbon, statuses: list<string>} */
        return $resolveScope->handle($request, $this->defaultFrom(), $this->defaultTo());
    }

    private function defaultFrom(): Carbon
    {
        return Carbon::today()->startOfMonth();
    }

    private function defaultTo(): Carbon
    {
        return Carbon::today()->endOfMonth();
    }

    /**
     * @param  array<string, mixed>  $scope
     * @return Collection<int, IncentivePlan>
     */
    private function plans(array $scope): Collection
    {
        return IncentivePlan::query()
            ->with(['user:id,name', 'branch:id,name', 'bonusPayments'])
            ->when($scope['branchIds'], fn (Builder $q) => $q->whereIn('branch_id', $scope['branchIds']))
            ->when($scope['userIds'], fn (Builder $q) => $q->whereIn('user_id', $scope['userIds']))
            ->when($scope['statuses'], fn (Builder $q) => $q->whereIn('status', $scope['statuses']))
            ->inPeriodRange($scope['from'], $scope['to'])
            ->orderByDesc('period_year')
            ->orderByDesc('period_month')
            ->get();
    }

    /**
     * Deductions have no status, so the plan status filter does not apply to them — applying it
     * would have emptied the table of every deduction for an employee without a plan in that
     * status.
     *
     * @param  array<string, mixed>  $scope
     * @return Collection<int, EmployeeDeduction>
     */
    private function deductions(array $scope): Collection
    {
        return EmployeeDeduction::query()
            ->with(['user:id,name', 'branch:id,name', 'deductedBy:id,name'])
            ->when($scope['branchIds'], fn (Builder $q) => $q->whereIn('branch_id', $scope['branchIds']))
            ->when($scope['userIds'], fn (Builder $q) => $q->whereIn('user_id', $scope['userIds']))
            ->deductedBetween($scope['from'], $scope['to'])
            ->orderByDesc('deducted_at')
            ->get();
    }

    /**
     * One row per employee with a plan or a deduction in the range — the union, not the
     * intersection, so an employee with a deduction and no plan stays visible, which is the most
     * important thing in the report.
     *
     * @param  Collection<int, IncentivePlan>  $plans
     * @param  Collection<int, EmployeeDeduction>  $deductions
     * @return array<int, array<string, mixed>>
     */
    private function summary(Collection $plans, Collection $deductions, bool $isSuper): array
    {
        $plansByUser = $plans->groupBy('user_id');
        $deductionsByUser = $deductions->groupBy('user_id');

        return $plansByUser->keys()
            ->merge($deductionsByUser->keys())
            ->unique()
            ->map(function (int $userId) use ($plansByUser, $deductionsByUser, $isSuper) {
                /** @var Collection<int, IncentivePlan> $userPlans */
                $userPlans = $plansByUser->get($userId, collect());
                /** @var Collection<int, EmployeeDeduction> $userDeductions */
                $userDeductions = $deductionsByUser->get($userId, collect());

                $target = (float) $userPlans->sum(fn (IncentivePlan $p) => (float) $p->target_amount);
                $achieved = (float) $userPlans->sum(fn (IncentivePlan $p) => (float) $p->achieved_amount);
                // Due: bonuses of plans that reached their target. Paid: what was actually written
                // in bonus_payments — and the difference is what has not been paid yet.
                $earned = (float) $userPlans->filter(fn (IncentivePlan $p) => $p->isTargetMet())->sum(fn (IncentivePlan $p) => $p->bonusAmount());
                $paid = (float) $userPlans->sum(fn (IncentivePlan $p) => (float) $p->bonusPayments->sum('amount'));
                $deducted = (float) $userDeductions->sum(fn (EmployeeDeduction $d) => (float) $d->amount);

                $first = $userPlans->first() ?? $userDeductions->first();

                return [
                    'userId' => $userId,
                    'userName' => $first?->user?->name,
                    'branchName' => $isSuper ? $first?->branch?->name : null,
                    'planCount' => $userPlans->count(),
                    'target' => round($target, 2),
                    'achieved' => round($achieved, 2),
                    'progressPct' => $target > 0 ? round($achieved / $target * 100, 1) : 0.0,
                    'bonusEarned' => round($earned, 2),
                    'bonusPaid' => round($paid, 2),
                    'deductions' => round($deducted, 2),
                    'deductionCount' => $userDeductions->count(),
                    // The net is on what was paid, not what is due: a deduction faces cash that
                    // went out, and is not subtracted from a bonus not paid yet.
                    'net' => round($paid - $deducted, 2),
                ];
            })
            ->sortByDesc('net')
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $summary
     * @return array<string, float|int>
     */
    private function totals(array $summary): array
    {
        $sum = fn (string $key) => round(array_sum(array_column($summary, $key)), 2);
        $target = $sum('target');
        $achieved = $sum('achieved');

        return [
            'employeeCount' => count($summary),
            'planCount' => (int) array_sum(array_column($summary, 'planCount')),
            'target' => $target,
            'achieved' => $achieved,
            'progressPct' => $target > 0 ? round($achieved / $target * 100, 1) : 0.0,
            'bonusEarned' => $sum('bonusEarned'),
            'bonusPaid' => $sum('bonusPaid'),
            'deductions' => $sum('deductions'),
            'deductionCount' => (int) array_sum(array_column($summary, 'deductionCount')),
            'net' => $sum('net'),
        ];
    }

    /**
     * Deductions by reason — the classification measures what they recur for (Task 253: by the
     * table's names, in its order).
     *
     * @param  Collection<int, EmployeeDeduction>  $deductions
     * @return array<int, array<string, mixed>>
     */
    private function byReason(Collection $deductions): array
    {
        return $deductions
            ->groupBy('deduction_reason_id')
            ->sortKeys()
            ->map(fn (Collection $rows) => [
                'reason' => (string) $rows->first()->deduction_reason_id,
                'reasonLabel' => $rows->first()->reason->name,
                'count' => $rows->count(),
                'amount' => round((float) $rows->sum(fn (EmployeeDeduction $d) => (float) $d->amount), 2),
            ])
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    private function planRow(IncentivePlan $plan): array
    {
        $target = (float) $plan->target_amount;
        $achieved = (float) $plan->achieved_amount;

        return [
            'id' => $plan->id,
            'userId' => $plan->user_id,
            'userName' => $plan->user?->name,
            'branchName' => $plan->branch?->name,
            'periodLabel' => sprintf('%02d/%d', $plan->period_month, $plan->period_year),
            'target' => round($target, 2),
            'achieved' => round($achieved, 2),
            'progressPct' => $target > 0 ? round($achieved / $target * 100, 1) : 0.0,
            'bonusAmount' => $plan->bonusAmount(),
            // Task 105: "2 of 3", or null if the lowest tier was not reached.
            'reachedTier' => ($reached = $plan->reachedTier()) ? $reached['number'].' من '.count($plan->tiers) : null,
            'bonusPaid' => round((float) $plan->bonusPayments->sum('amount'), 2),
            'status' => $plan->status->value,
            'statusLabel' => $plan->status->label(),
        ];
    }

    /** @return array<string, mixed> */
    private function deductionRow(EmployeeDeduction $deduction): array
    {
        return [
            'id' => $deduction->id,
            'userId' => $deduction->user_id,
            'userName' => $deduction->user?->name,
            'branchName' => $deduction->branch?->name,
            'amount' => round((float) $deduction->amount, 2),
            'reasonLabel' => $deduction->reason->name,
            'reasonText' => $deduction->reasonLabel(),
            'deductedBy' => $deduction->deductedBy?->name,
            'deductedAt' => $deduction->deducted_at?->toDateString(),
            'notes' => $deduction->notes,
        ];
    }

    /**
     * Employees available for filtering: the branch's active employees — the same list as the
     * incentives screen.
     *
     * @param  array<string, mixed>  $scope
     * @return Collection<int, array{id: int, name: string}>
     */
    private function employeeOptions(array $scope): Collection
    {
        return User::query()
            ->whereHas('roles', fn (Builder $q) => $q->where('name', Roles::EMPLOYEE->value))
            ->when($scope['branchIds'], fn (Builder $q) => $q->whereIn('branch_id', $scope['branchIds']))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])
            ->values();
    }
}
