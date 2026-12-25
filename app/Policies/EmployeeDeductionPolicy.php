<?php

namespace App\Policies;

use App\Models\EmployeeDeduction;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Task 74: "management has the permission to apply a deduction" — meaning the super admin and
 * branch manager alone, and the branch manager only within their branch. `delete` and `update` are
 * for whoever may apply it: deletion is soft, and an edit is written in the activity log — so the
 * trace remains in both cases.
 */
class EmployeeDeductionPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->roleName->isSuperAdmin() || $user->roleName->isBranchAdmin();
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    /** The deducted employee must be in the applier's branch — except for the super admin. */
    public function applyTo(User $user, User $employee): bool
    {
        if ($user->roleName->isSuperAdmin()) {
            return true;
        }

        $employeeBranchId = $employee->getAttributes()['branch_id'] ?? null;

        return $user->roleName->isBranchAdmin()
            && $employeeBranchId !== null
            && (int) $employeeBranchId === $user->branchId;
    }

    public function view(User $user, EmployeeDeduction $deduction): bool
    {
        return $user->roleName->isSuperAdmin()
            || ($user->roleName->isBranchAdmin() && $deduction->branch_id === $user->branchId);
    }

    /**
     * Client notes: "the ability to delete deductions". Whoever may apply a deduction may cancel
     * it, and in their own branch alone — exactly like the `applyTo` condition.
     */
    public function delete(User $user, EmployeeDeduction $deduction): bool
    {
        return $this->view($user, $deduction);
    }

    /**
     * Task 126: "add an edit button when recording a deduction" — with the same condition as
     * deletion.
     */
    public function update(User $user, EmployeeDeduction $deduction): bool
    {
        return $this->view($user, $deduction);
    }
}
