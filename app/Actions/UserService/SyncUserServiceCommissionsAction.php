<?php

namespace App\Actions\UserService;

use App\Models\UserService;
use Illuminate\Support\Facades\DB;

class SyncUserServiceCommissionsAction
{
    /**
     * Upsert (or clear) per-employee commission rates for a set of
     * (user, branch_service) pairs. A pair with neither a rate nor a fixed
     * amount is removed — the employee then earns 0% on that service (zero
     * fallback). A fixed amount (per unit) replaces the rate.
     *
     * @param  list<array{user_id: int, branch_service_id: int, commission_pct: float|null, commission_amount?: float|null}>  $pairs
     */
    public function handle(array $pairs): void
    {
        DB::transaction(function () use ($pairs): void {
            foreach ($pairs as $pair) {
                $key = [
                    'user_id' => $pair['user_id'],
                    'branch_service_id' => $pair['branch_service_id'],
                ];

                $amount = $pair['commission_amount'] ?? null;

                if ($pair['commission_pct'] === null && $amount === null) {
                    UserService::query()->where($key)->delete();

                    continue;
                }

                UserService::query()->updateOrCreate($key, [
                    'commission_override_pct' => $amount === null ? $pair['commission_pct'] : 0,
                    'commission_amount' => $amount,
                ]);
            }
        });
    }
}
