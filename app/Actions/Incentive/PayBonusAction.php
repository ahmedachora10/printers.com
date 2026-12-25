<?php

namespace App\Actions\Incentive;

use App\Enums\IncentivePlanStatusEnum;
use App\Models\BonusPayment;
use App\Models\IncentivePlan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PayBonusAction
{
    public function __construct(private RecalculateIncentivePlanAction $recalculate) {}

    /**
     * Task 230: pays the **highest tier reached** as soon as the achieved amount gets there (even
     * before month end, Task 214), as the difference between its bonus and what the plan already
     * paid. Lower unpaid tiers are included in it. The plan is frozen (Paid) once nothing is left
     * to pay.
     *
     * Task 283: whatever was carried against the employee from earlier bonuses (a refund revised
     * after payout) is deducted here; the payment records what left in cash (possibly zero), and
     * the settlement goes on the columns of both plans.
     *
     * @param  array<string, mixed>  $data
     */
    public function handle(IncentivePlan $plan, array $data): BonusPayment
    {
        return DB::transaction(function () use ($plan, $data) {
            $plan = IncentivePlan::query()->lockForUpdate()->findOrFail($plan->id);

            if ($plan->status === IncentivePlanStatusEnum::Paid) {
                throw ValidationException::withMessages([
                    'incentive_plan_id' => 'تم صرف مكافأة هذه الخطة مسبقاً.',
                ]);
            }

            // Settle on the latest sales figures before paying out.
            $this->recalculate->handle($plan);

            $tier = $plan->reachedTier();
            if ($tier === null) {
                throw ValidationException::withMessages([
                    'incentive_plan_id' => 'لم يتم تحقيق هدف هذه الخطة بعد.',
                ]);
            }

            $amount = $plan->payableNow();
            if ($amount <= 0) {
                throw ValidationException::withMessages([
                    'incentive_plan_id' => 'تم صرف مكافأة هذه الشريحة مسبقاً.',
                ]);
            }

            $deducted = 0.0;
            $months = [];
            $carriers = IncentivePlan::query()->whereKey($plan->deductibleCarriers()->modelKeys())
                ->orderBy('period_year')->orderBy('period_month')->lockForUpdate()->get();
            foreach ($carriers as $carrier) {
                $take = min(round($amount - $deducted, 2), (float) $carrier->carry_due);
                if ($take <= 0) {
                    continue;
                }
                $carrier->update([
                    'carry_due' => round((float) $carrier->carry_due - $take, 2),
                    'carry_settled' => round((float) $carrier->carry_settled - $take, 2),
                ]);
                $deducted = round($deducted + $take, 2);
                $months[] = sprintf('%02d/%d', $carrier->period_month, $carrier->period_year);
            }
            if ($deducted > 0) {
                $plan->update(['carry_settled' => round((float) $plan->carry_settled + $deducted, 2)]);
                $note = 'خُصم '.number_format($deducted, 2).' ر.س فرق مكافأة '.implode('، ', $months);
                $data['notes'] = filled($data['notes'] ?? null) ? $data['notes'].' — '.$note : $note;
            }

            $payment = BonusPayment::create([
                'incentive_plan_id' => $plan->id,
                'tier_number' => $tier['number'],
                'paid_by' => auth()->id(),
                'amount' => round($amount - $deducted, 2),
                // Task 252: the date chosen by the payer, at the time of payment so payments keep
                // their order.
                'paid_at' => Carbon::parse($data['paid_at'] ?? now())->setTimeFrom(now()),
                'notes' => $data['notes'] ?? null,
            ]);

            if ($plan->load('bonusPayments')->isFullyPaid()) {
                $plan->update(['status' => IncentivePlanStatusEnum::Paid]);
            }

            return $payment;
        });
    }
}
