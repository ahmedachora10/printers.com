<?php

namespace App\Policies;

use App\Models\ExpenseCategory;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Task 102 — the ownership rule of payment methods (Task 59): the branch manager writes their
 * branch's categories alone, and a general category — seen by every branch — is the super admin's
 * alone.
 */
class ExpenseCategoryPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->roleName->isSuperAdmin() || $user->roleName->isBranchAdmin();
    }

    public function create(User $user): bool
    {
        // A manager without a branch would have written a general category; `branch_id` is pinned
        // in the Form Request.
        return $user->roleName->isSuperAdmin()
            || ($user->roleName->isBranchAdmin() && $user->branchId !== null);
    }

    public function update(User $user, ExpenseCategory $expenseCategory): bool
    {
        return $this->owns($user, $expenseCategory);
    }

    public function delete(User $user, ExpenseCategory $expenseCategory): bool
    {
        return $this->owns($user, $expenseCategory);
    }

    private function owns(User $user, ExpenseCategory $expenseCategory): bool
    {
        if ($user->roleName->isSuperAdmin()) {
            return true;
        }

        // Task 238: a category scoped to their branch alone — neither the general ones nor those
        // shared with other branches.
        return $user->roleName->isBranchAdmin() && $expenseCategory->isOwnedBy($user->branchId);
    }
}
