<?php

namespace App\Actions\UserService;

use App\Enums\Roles;
use App\Models\BranchService;
use App\Models\User;
use App\Models\UserService;
use Illuminate\Support\Facades\DB;

/**
 * Task 85: attaching a new service to a branch writes a commission row for each of its employees at
 * their base commission (`users.base_commission_pct`).
 *
 * ⚠️ The rule itself is not repealed: "no row in `user_services` = zero percent" stands (see {@see
 * UserService} and `CalculateServiceInvoiceAction`). What changed is that the row is actually
 * written, not that the fallback now reads the base commission — had the fallback read it, an
 * employee never granted a service would earn commission on it retroactively in every old invoice
 * that is read again. The number written here stays visible on the employee screen and can be
 * edited or deleted, unlike a hidden fallback that shows nowhere.
 */
class SeedUserServiceCommissionsAction
{
    /**
     * @param  float|null  $pct  One rate for everyone instead of each one's base commission —
     *                           a product sold as a service is activated with its rate
     *                           (SellProductAsServiceAction).
     * @return int Number of rows written
     */
    public function handle(BranchService $branchService, ?float $pct = null): int
    {
        return DB::transaction(function () use ($branchService, $pct): int {
            $employees = User::query()
                ->where('branch_id', $branchService->branch_id)
                ->where('is_active', true)
                ->whereHas('roles', fn ($q) => $q->where('name', Roles::EMPLOYEE->value))
                ->pluck('base_commission_pct', 'id')
                ->when($pct !== null, fn ($rates) => $rates->map(fn () => $pct))
                // A zero commission is not written: a zero row equals its absence, and there is no
                // need for rows with no effect cluttering the screen.
                ->filter(fn ($rate) => (float) $rate > 0);

            if ($employees->isEmpty()) {
                return 0;
            }

            // An existing row is not overwritten: a new link does not erase an earlier manual
            // change.
            $existing = UserService::query()
                ->where('branch_service_id', $branchService->id)
                ->whereIn('user_id', $employees->keys())
                ->pluck('user_id');

            $rows = $employees
                ->except($existing->all())
                ->map(fn ($pct, $userId) => [
                    'user_id' => $userId,
                    'branch_service_id' => $branchService->id,
                    'commission_override_pct' => $pct,
                    'created_at' => now(),
                    'updated_at' => now(),
                ])
                ->values()
                ->all();

            if ($rows === []) {
                return 0;
            }

            // One bulk insert — not a query per employee in a branch that may have dozens.
            UserService::query()->insert($rows);

            return count($rows);
        });
    }
}
