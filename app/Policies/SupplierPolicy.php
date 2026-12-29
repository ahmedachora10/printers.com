<?php

namespace App\Policies;

use App\Enums\ProductPermissionEnum;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class SupplierPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->roleName->isSuperAdmin()
            || $user->roleName->isBranchAdmin()
            || $user->roleName->isAccountant()
            || $user->managesProducts(ProductPermissionEnum::PURCHASING);
    }

    public function view(User $user, Supplier $supplier): bool
    {
        return ($user->roleName->isSuperAdmin()
            || $user->roleName->isBranchAdmin()
            || $user->roleName->isAccountant()
            || $user->managesProducts(ProductPermissionEnum::PURCHASING))
            && ($user->roleName->isSuperAdmin() || $user->branch_id === $supplier->branch_id);
    }

    public function create(User $user): bool
    {
        return $user->roleName->isSuperAdmin() || $user->roleName->isBranchAdmin() || $user->managesProducts(ProductPermissionEnum::PURCHASING);
    }

    public function update(User $user, Supplier $supplier): bool
    {
        return ($user->roleName->isSuperAdmin() || $user->roleName->isBranchAdmin() || $user->managesProducts(ProductPermissionEnum::PURCHASING))
            && ($user->roleName->isSuperAdmin() || $user->branch_id === $supplier->branch_id);
    }

    public function delete(User $user, Supplier $supplier): bool
    {
        return ($user->roleName->isSuperAdmin() || $user->roleName->isBranchAdmin() || $user->managesProducts(ProductPermissionEnum::PURCHASING))
            && ($user->roleName->isSuperAdmin() || $user->branch_id === $supplier->branch_id);
    }
}
