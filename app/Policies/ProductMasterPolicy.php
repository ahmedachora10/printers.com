<?php

namespace App\Policies;

use App\Models\ProductMaster;
use App\Models\User;

/**
 * The master card (answers of 10 December): the super admin and the branch manager create it, and
 * the super admin alone edits its core data and links it to branches (Task 302): a branch manager
 * does not see another branch's card before that.
 */
class ProductMasterPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->roleName->isSuperAdmin() || $user->roleName->isBranchAdmin();
    }

    public function update(User $user, ProductMaster $master): bool
    {
        return $user->roleName->isSuperAdmin();
    }
}
