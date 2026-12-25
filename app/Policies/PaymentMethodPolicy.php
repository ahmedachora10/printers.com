<?php

namespace App\Policies;

use App\Models\PaymentMethod;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Task 59 — "control over adding and deleting payment methods".
 *
 * The ownership rule is the same as the price list's (Task 47): the branch manager writes their
 * branch's rows alone, and touches neither a general row — editing it changes the payment picker in
 * every branch — nor another branch's. The super admin owns everything.
 */
class PaymentMethodPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->roleName->isSuperAdmin() || $user->roleName->isBranchAdmin();
    }

    public function create(User $user): bool
    {
        // The branch manager adds for their branch; `branch_id` is pinned on the server in the Form
        // Request, so it cannot be bypassed by a direct request.
        return $user->roleName->isSuperAdmin()
            || ($user->roleName->isBranchAdmin() && $user->branchId !== null);
    }

    public function update(User $user, PaymentMethod $paymentMethod): bool
    {
        return $this->owns($user, $paymentMethod);
    }

    public function delete(User $user, PaymentMethod $paymentMethod): bool
    {
        return $this->owns($user, $paymentMethod);
    }

    /**
     * General ones and those shared between branches are the super admin's alone; a method of one
     * branch alone belongs to its manager (Task 242).
     */
    private function owns(User $user, PaymentMethod $paymentMethod): bool
    {
        if ($user->roleName->isSuperAdmin()) {
            return true;
        }

        return $user->roleName->isBranchAdmin() && $paymentMethod->isOwnedBy($user->branchId);
    }
}
