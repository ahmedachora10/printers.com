<?php

namespace App\Policies;

use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Task 237 — the expense categories rule: the branch manager adds for their branch and edits what
 * is scoped to it alone; general ones and those shared between branches are the super admin's.
 */
class ProductCategoryPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->roleName->isSuperAdmin() || $user->roleName->isBranchAdmin();
    }

    public function view(User $user, ProductCategory $productCategory): bool
    {
        return $user->roleName->isSuperAdmin() || $user->roleName->isBranchAdmin();
    }

    public function create(User $user): bool
    {
        // A manager without a branch would have written a general category; the branches are pinned
        // in the Form Request.
        return $user->roleName->isSuperAdmin()
            || ($user->roleName->isBranchAdmin() && $user->branchId !== null);
    }

    public function update(User $user, ProductCategory $productCategory): bool
    {
        return $this->owns($user, $productCategory);
    }

    public function delete(User $user, ProductCategory $productCategory): bool
    {
        return $this->owns($user, $productCategory);
    }

    /** Task 262(b): merging, and stopping a category per branch — the super admin. */
    public function merge(User $user): bool
    {
        return $user->roleName->isSuperAdmin();
    }

    public function restore(User $user, ProductCategory $productCategory): bool
    {
        return $user->roleName->isSuperAdmin();
    }

    public function forceDelete(User $user, ProductCategory $productCategory): bool
    {
        return $user->roleName->isSuperAdmin();
    }

    private function owns(User $user, ProductCategory $productCategory): bool
    {
        return $user->roleName->isSuperAdmin()
            || ($user->roleName->isBranchAdmin() && $productCategory->isOwnedBy($user->branchId));
    }
}
