<?php

namespace App\Policies;

use App\Models\DeliveryProvider;
use App\Models\DeliveryZone;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Task 93 — drivers and price zones are governed by the same rule: the branch manager manages what
 * belongs to their branch, and the super admin owns everything. One policy registered for both
 * models.
 *
 * Simpler than `PaymentMethodPolicy`: there are no general rows to except here, since the client
 * settled that each branch has its own lists — so ownership is a single equality condition.
 */
class ShippingPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->roleName->isSuperAdmin() || $user->roleName->isBranchAdmin();
    }

    public function create(User $user): bool
    {
        // `branch_id` is pinned on the server in the Form Request, so a branch manager does not
        // write for another branch even if they send an id in the request.
        return $user->roleName->isSuperAdmin()
            || ($user->roleName->isBranchAdmin() && $user->branchId !== null);
    }

    public function update(User $user, DeliveryProvider|DeliveryZone $model): bool
    {
        return $this->owns($user, $model);
    }

    public function delete(User $user, DeliveryProvider|DeliveryZone $model): bool
    {
        return $this->owns($user, $model);
    }

    /**
     * Task 127 — reading the delivery statement alone, with the accountant included. Deliberately
     * separate from `viewAny`: the accountant follows what the drivers are due and neither adds a
     * driver nor prices a zone.
     */
    public function viewDeliveries(User $user): bool
    {
        return $this->viewAny($user)
            || (($user->roleName->isAccountant() || $user->roleName->isAuditor()) && $user->branchId !== null);
    }

    /**
     * Task 111 — settling the driver's wage and cancelling it, in the request's branch.
     *
     * Task 152: and the accountant on their branch, settling and cancelling like its manager. The
     * settlement is created approved even though the accountant does not approve expenses
     * (`approveAny`) — a deliberate exception, since a settlement expense is only managed from the
     * statement and `ExpensePolicy` locks it there.
     */
    public function settle(User $user, int $branchId): bool
    {
        return $user->roleName->isSuperAdmin()
            || (($user->roleName->isBranchAdmin() || $user->roleName->isAccountant()) && $user->branchId === $branchId);
    }

    private function owns(User $user, DeliveryProvider|DeliveryZone $model): bool
    {
        if ($user->roleName->isSuperAdmin()) {
            return true;
        }

        return $user->roleName->isBranchAdmin()
            && $user->branchId !== null
            && $model->branch_id === $user->branchId;
    }
}
