<?php

namespace App\Policies;

use App\Models\ServiceTemplate;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class ServiceTemplatePolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, ServiceTemplate $serviceTemplate): bool
    {
        return true;
    }

    /**
     * Task 45: the branch manager creates their own services without going back to the admin — and
     * it is the controller that ties the new template to their branch, so they cannot create a
     * general service.
     */
    public function create(User $user): bool
    {
        return $user->roleName->isSuperAdmin() || $user->roleName->isBranchAdmin();
    }

    /**
     * The branch manager edits only what their branch created; general services are the super
     * admin's alone.
     */
    public function update(User $user, ServiceTemplate $serviceTemplate): bool
    {
        return $user->roleName->isSuperAdmin() || $this->ownsTemplate($user, $serviceTemplate);
    }

    /**
     * Task 83: duplicating is creating and editing at once — whoever duplicates a general template
     * creates a general template, which is what Task 45 bars the branch manager from. So the
     * condition is the edit condition itself.
     */
    public function duplicate(User $user, ServiceTemplate $serviceTemplate): bool
    {
        return $this->create($user) && $this->update($user, $serviceTemplate);
    }

    public function delete(User $user, ServiceTemplate $serviceTemplate): bool
    {
        return $user->roleName->isSuperAdmin() || $this->ownsTemplate($user, $serviceTemplate);
    }

    /** A service created by this very branch's manager — not a general service nor another branch's. */
    private function ownsTemplate(User $user, ServiceTemplate $serviceTemplate): bool
    {
        return $user->roleName?->isBranchAdmin() === true
            && $serviceTemplate->branch_id !== null
            && $serviceTemplate->branch_id === $user->branchId;
    }

    public function restore(User $user, ServiceTemplate $serviceTemplate): bool
    {
        return $user->roleName->isSuperAdmin();
    }

    public function forceDelete(User $user, ServiceTemplate $serviceTemplate): bool
    {
        return $user->roleName->isSuperAdmin();
    }
}
