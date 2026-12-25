<?php

namespace App\Actions\Customer;

use App\Enums\CustomerTierEnum;
use App\Models\CustomerBranch;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Manually override a customer's loyalty tier — in one branch, since the tier is per branch.
 *
 * The override alone does not hold: the tier is derived from cumulative spend on every paid invoice
 * — both up and down — so any tier that disagrees with the customer's spend is undone at the first
 * earning. That is why this action accepts an optional cumulative spend correction alongside it,
 * which is what makes the override final.
 *
 * The reason is mandatory and kept in the activity log, so every manual change to money a customer
 * is entitled to leaves a reviewable trace.
 */
class OverrideCustomerTierAction
{
    /** @param array{tier: string, cumulative_spend?: float|string|null, reason: string} $data */
    public function handle(CustomerBranch $account, array $data, User $actor): CustomerBranch
    {
        return DB::transaction(function () use ($account, $data, $actor) {
            $previousTier = $account->tier;
            $previousSpend = (float) $account->cumulative_spend;

            $attributes = ['tier' => CustomerTierEnum::from($data['tier'])];

            if (($data['cumulative_spend'] ?? null) !== null && $data['cumulative_spend'] !== '') {
                $attributes['cumulative_spend'] = round((float) $data['cumulative_spend'], 2);
            }

            $account->update($attributes);

            activity('customers')
                ->performedOn($account->customer)
                ->causedBy($actor)
                ->withProperties([
                    'branch_id' => $account->branch_id,
                    'from_tier' => $previousTier->value,
                    'to_tier' => $account->tier->value,
                    'from_cumulative_spend' => $previousSpend,
                    'to_cumulative_spend' => (float) $account->cumulative_spend,
                    'reason' => $data['reason'],
                ])
                ->log('تعديل يدوي لمستوى الولاء');

            return $account->refresh();
        });
    }
}
