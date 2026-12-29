<?php

namespace App\Policies;

use App\Enums\ProductPermissionEnum;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class StockMovementPolicy
{
    use HandlesAuthorization;

    /**
     * Viewing the ledger is a read-only audit; accountants may view too.
     */
    public function viewAny(User $user): bool
    {
        return $user->roleName->isSuperAdmin()
            || $user->roleName->isBranchAdmin()
            || $user->roleName->isAccountant()
            || $user->managesProducts(ProductPermissionEnum::ADJUST_STOCK);
    }

    /**
     * Recording manual movements (opening stock / adjustments) is admin-only.
     */
    public function create(User $user): bool
    {
        return $user->roleName->isSuperAdmin() || $user->roleName->isBranchAdmin() || $user->managesProducts(ProductPermissionEnum::ADJUST_STOCK);
    }
}
