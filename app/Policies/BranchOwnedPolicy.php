<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Rows owned by a branch (network devices — Task 146, bank accounts — Task 187): the branch manager
 * manages their branch's rows, and the super admin every branch's.
 */
class BranchOwnedPolicy
{
    public function create(User $user): bool
    {
        return $user->roleName->isSuperAdmin()
            || ($user->roleName->isBranchAdmin() && $user->branchId !== null);
    }

    public function update(User $user, Model $model): bool
    {
        return $user->roleName->isSuperAdmin()
            || ($user->roleName->isBranchAdmin() && $user->branchId === $model->branch_id);
    }

    public function delete(User $user, Model $model): bool
    {
        return $this->update($user, $model);
    }
}
