<?php

namespace App\Policies;

use App\Http\Requests\ProductMaster\LinkProductMasterRequest;
use App\Models\ProductMaster;
use App\Models\User;

/**
 * The master card (answers of 10 December): the super admin and the branch manager create it, and
 * the super admin alone edits its core data. A branch manager only links an existing card to their
 * branch — and the request ({@see LinkProductMasterRequest}) pins it to that.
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
