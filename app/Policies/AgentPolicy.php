<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Agent permissions — an explicit swap by the client's decision (Tasks 40 and 41): control over
 * agent data (viewing, creating, editing and deleting) is taken from the accountant and stays with
 * the branch manager alone, and in return the accountant is granted **paying** the agent's
 * commission. That is exactly the reverse of the earlier split: they used to edit and not pay, and
 * now they pay and do not edit.
 */
class AgentPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->roleName->isSuperAdmin()
            || $user->roleName->isBranchAdmin();
    }

    public function view(User $user, User $agent): bool
    {
        return $this->viewAny($user) && $this->sharesBranch($user, $agent);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, User $agent): bool
    {
        return $this->viewAny($user) && $this->sharesBranch($user, $agent);
    }

    public function delete(User $user, User $agent): bool
    {
        return $this->update($user, $agent);
    }

    /**
     * Whether the actor may settle rebate payments for this agent. The
     * accountant disburses for the agents of his own branch — he is the one who
     * hands over the money — even though he may no longer edit their record.
     */
    public function pay(User $user, User $agent): bool
    {
        return ($user->roleName->isSuperAdmin()
            || $user->roleName->isBranchAdmin()
            || $user->roleName->isAccountant())
            && $this->sharesBranch($user, $agent);
    }

    public function restore(User $user, User $agent): bool
    {
        return ($user->roleName->isSuperAdmin() || $user->roleName->isBranchAdmin())
            && $this->sharesBranch($user, $agent);
    }

    public function forceDelete(User $user, User $agent): bool
    {
        return $user->roleName->isSuperAdmin();
    }

    /**
     * An agent may be linked to several branches, so the actor shares a branch
     * with them when their own branch is among those links — not merely when it
     * matches the agent's primary `branch_id`.
     */
    private function sharesBranch(User $user, User $agent): bool
    {
        if ($user->roleName->isSuperAdmin()) {
            return true;
        }

        $branchId = $user->branchId;

        return $branchId !== null && $agent->termsForBranch($branchId) !== null;
    }
}
