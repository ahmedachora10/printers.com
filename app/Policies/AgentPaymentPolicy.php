<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * The agent commission payout screen. The accountant is included (Task 41) — they are the one who
 * pays — and who may pay which particular agent is settled by AgentPolicy::pay inside the
 * controller, not by this permission.
 */
class AgentPaymentPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->roleName->isSuperAdmin()
            || $user->roleName->isBranchAdmin()
            || $user->roleName->isAccountant();
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }
}
