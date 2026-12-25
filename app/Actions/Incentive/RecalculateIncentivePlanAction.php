<?php

namespace App\Actions\Incentive;

use App\Actions\Report\CollectionEvents;
use App\Enums\IncentivePlanStatusEnum;
use App\Models\IncentivePlan;
use App\Models\ServiceInvoice;
use App\Notifications\IncentiveShortfallNotification;
use App\Support\BranchNotifiables;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

class RecalculateIncentivePlanAction
{
    public function __construct(private readonly CollectionEvents $events) {}

    /**
     * Refresh a plan's achieved sales and derive its status. A paid plan is
     * frozen — its payout is already recorded and must not be re-evaluated.
     */
    public function handle(IncentivePlan $plan): IncentivePlan
    {
        if ($plan->status === IncentivePlanStatusEnum::Paid) {
            return $plan;
        }

        // Task 203: the sales of a finished month are not recomputed — any later refund counts in
        // the month it was recorded. A new plan for a past month is computed once, on creation.
        $achieved = $plan->periodEnded() && ! $plan->wasRecentlyCreated
            ? (float) $plan->achieved_amount
            : $this->achievedSales($plan);

        return $this->store($plan, $achieved);
    }

    private function store(IncentivePlan $plan, float $achieved, float $carry = 0): IncentivePlan
    {
        $plan->achieved_amount = $achieved;
        // The carried amount never exceeds what is overpaid now: an achieved amount that rises
        // again cancels it.
        $plan->carry_due = min(max((float) $plan->carry_due + $carry, 0), max($plan->paidOver(), 0));
        $plan->status = $this->deriveStatus($plan, $achieved);
        $plan->save();

        return $plan;
    }

    /**
     * Task 283 (client answer 24/12) — a refund that was revised or undone: its month's plan is
     * recomputed even if the month ended or the plan was paid, because this is a correction, not a
     * new refund. The earlier payout is untouched: any increase in the entitlement becomes payable,
     * and any decrease is carried to the next bonus (carry_due) — only the decrease of this
     * revision; what an ordinary refund took off after payout stays the manager's decision as
     * before (Task 160).
     */
    private function revise(IncentivePlan $plan, float $dueBefore): void
    {
        $plan = IncentivePlan::query()->lockForUpdate()->findOrFail($plan->id);
        $plan->achieved_amount = $achieved = $this->achievedSales($plan);

        $this->store($plan, $achieved, $dueBefore - $plan->due());
    }

    /**
     * The entitlement of each of the invoice's plans in the refund month, by the live achieved
     * amount — read before the revision so that its own effect can be isolated.
     *
     * @return array<int, float> plan_id ⇒ entitlement
     */
    public function duesInMonth(ServiceInvoice $invoice, CarbonInterface $at): array
    {
        return $this->plansFor($invoice, collect([CarbonImmutable::parse($at)]))
            ->mapWithKeys(function (IncentivePlan $plan) {
                $plan->achieved_amount = $this->achievedSales($plan);

                return [$plan->id => $plan->due()];
            })->all();
    }

    /**
     * Plans of the invoice owner and helpers in the given months.
     *
     * @param  Collection<int, CarbonImmutable>  $periods
     * @return Collection<int, IncentivePlan>
     */
    private function plansFor(ServiceInvoice $invoice, Collection $periods): Collection
    {
        return IncentivePlan::query()
            ->whereIn('user_id', $invoice->helpers()->pluck('user_id')->push($invoice->user_id))
            ->where('branch_id', $invoice->branch_id)
            ->where(fn ($q) => $periods->each(fn (CarbonImmutable $at) => $q->orWhere(fn ($p) => $p
                ->where('period_year', $at->year)
                ->where('period_month', $at->month))))
            ->get();
    }

    /**
     * Achieved = the employee's sales in the plan month by collection events (CollectionEvents):
     *
     * - Task 201: each payment counts for its own amount in the month it was received, not the
     *   whole invoice at the first payment. An invoice settled at the sale counts in full on its
     *   payment day.
     * - Task 203: a refund (partial or full) is a negative event in the month it was recorded, so a
     *   closed month is untouched, and only what was counted before is subtracted. The achieved
     *   amount may go negative, and stays in its month without being carried over.
     * - Helpers: each helper's share of every event is credited to them and taken off the invoice
     *   owner.
     */
    public function achievedSales(IncentivePlan $plan): float
    {
        $start = CarbonImmutable::create($plan->period_year, $plan->period_month, 1)->startOfMonth();

        return round((float) $this->events->perEmployee('service_invoices', [
            'branchIds' => [$plan->branch_id],
            'from' => $start,
            'to' => $start->endOfMonth(),
        ])->where('events.user_id', $plan->user_id)->sum('events.realized'), 2);
    }

    /**
     * Called after every payment, approval or refund: updates the plans of the invoice owner and
     * helpers for each month holding a collection event of the invoice. A paid plan is not
     * recomputed — if its achieved amount drops below the target only the branch manager is
     * notified, and no automatic deduction is recorded.
     *
     * @param  array<int, float>|null  $revisedDues  Refund revision (Task 283): duesInMonth before it — its plans go to revise()
     */
    public function refreshForInvoice(ServiceInvoice $invoice, ?array $revisedDues = null): void
    {
        $periods = $invoice->payments()->pluck('paid_at')
            ->push($invoice->paid_at)
            ->merge($invoice->refunds()->pluck('created_at'))
            ->filter()
            ->map(fn ($at) => CarbonImmutable::parse($at))
            ->unique(fn (CarbonImmutable $at) => $at->format('Y-n'));

        IncentivePlan::query()->findMany(array_keys($revisedDues ?? []))
            ->each(fn (IncentivePlan $plan) => $this->revise($plan, $revisedDues[$plan->id]));

        if ($periods->isEmpty()) {
            return;
        }

        foreach ($this->plansFor($invoice, $periods) as $plan) {
            if (isset($revisedDues[$plan->id])) {
                continue;
            }

            // Task 214: a paid tier is not clawed back; the achieved amount dropping below its
            // threshold only raises a notice.
            $achieved = $plan->status === IncentivePlanStatusEnum::Paid
                ? $this->achievedSales($plan)
                : (float) $this->handle($plan)->achieved_amount;

            if ($achieved < $plan->paidThreshold()) {
                Notification::send(
                    BranchNotifiables::forBranch((int) $plan->branch_id, ['branch-admin']),
                    new IncentiveShortfallNotification($plan, $invoice),
                );
            }
        }
    }

    private function deriveStatus(IncentivePlan $plan, float $achieved): IncentivePlanStatusEnum
    {
        // Task 214: a finished month with every reached tier paid — nothing left to pay.
        if ($plan->isFullyPaid()) {
            return IncentivePlanStatusEnum::Paid;
        }

        // target_amount is the lowest tier (Task 105) — reaching it is enough for "achieved".
        if ($achieved >= (float) $plan->target_amount) {
            return IncentivePlanStatusEnum::Achieved;
        }

        // Target not met. Once the month is over the plan can no longer recover.
        return $plan->periodEnded()
            ? IncentivePlanStatusEnum::Missed
            : IncentivePlanStatusEnum::Active;
    }
}
