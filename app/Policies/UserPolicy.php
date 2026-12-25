<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class UserPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->roleName->isSuperAdmin() || $user->roleName->isBranchAdmin();
    }

    public function view(User $user, User $model): bool
    {
        return $user->roleName->isSuperAdmin() || $this->managesInBranch($user, $model);
    }

    public function create(User $user): bool
    {
        return $user->roleName->isSuperAdmin() || $user->roleName->isBranchAdmin();
    }

    public function update(User $user, User $model): bool
    {
        return $user->roleName->isSuperAdmin() || $this->managesInBranch($user, $model);
    }

    public function delete(User $user, User $model): bool
    {
        if ($user->id === $model->id) {
            return false;
        }

        return $user->roleName->isSuperAdmin() || $this->managesInBranch($user, $model);
    }

    /**
     * Sign in as another user. Reserved for admins, and never targets a deactivated account or
     * yourself. Branch-admins are confined to their own branch staff.
     *
     * Task 129: a branch manager is a legitimate target — for the super admin alone. A branch
     * manager impersonating another branch manager is a role promoting itself, so it stays
     * forbidden. And the super admin is never impersonated: there is no impersonating the top peer.
     */
    public function impersonate(User $user, User $model): bool
    {
        if ($user->id === $model->id) {
            return false;
        }

        if (! $model->is_active) {
            return false;
        }

        if ($model->hasRole('super-admin')) {
            return false;
        }

        if ($model->hasRole('branch-admin')) {
            return $user->roleName->isSuperAdmin();
        }

        return $user->roleName->isSuperAdmin() || $this->managesInBranch($user, $model);
    }

    /**
     * Task 86: the employee file's attachments — whoever manages them sees them, and the employee
     * sees their own file. A CV is personal data, so neither a colleague in the branch nor another
     * branch's manager sees it.
     */
    public function viewAttachments(User $user, User $model): bool
    {
        return $user->id === $model->id || $this->manageAttachments($user, $model);
    }

    /**
     * Uploading and deleting are for management alone: the employee reads their file and does not
     * edit it.
     */
    public function manageAttachments(User $user, User $model): bool
    {
        return $user->roleName->isSuperAdmin() || $this->managesInBranch($user, $model);
    }

    public function restore(User $user, User $model): bool
    {
        return $user->roleName->isSuperAdmin();
    }

    public function forceDelete(User $user, User $model): bool
    {
        return $user->roleName->isSuperAdmin();
    }

    /**
     * Task 115: reading a user's activity log. The super admin reads everyone's — branch managers'
     * included — and a branch manager reads the logs of only those they manage in their branch. No
     * one reads their own from here: the log is a review tool, not a personal page.
     */
    public function viewActivity(User $user, User $model): bool
    {
        return $user->roleName->isSuperAdmin() || $this->managesInBranch($user, $model);
    }

    /**
     * A branch-admin may manage staff (accountant/employee/agent) within their own branch,
     * but never other super-admins or branch-admins.
     */
    private function managesInBranch(User $user, User $model): bool
    {
        if (! $user->roleName->isBranchAdmin()) {
            return false;
        }

        if ($model->hasRole(['super-admin', 'branch-admin'])) {
            return false;
        }

        return $user->branchId !== null && $model->branch_id === $user->branchId;
    }
}
