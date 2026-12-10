<?php

namespace App\Policies;

use App\Http\Requests\ProductMaster\LinkProductMasterRequest;
use App\Models\ProductMaster;
use App\Models\User;

/**
 * البطاقة الرئيسية (أجوبة 10 ديسمبر): يُنشئها مدير النظام ومدير الفرع، ويعدّل
 * بياناتها الأساسية مدير النظام وحده. مدير الفرع يربط بطاقةً قائمة بفرعه فقط —
 * والطلب ({@see LinkProductMasterRequest}) يثبّته عليه.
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

    public function link(User $user, ProductMaster $master): bool
    {
        return $user->roleName->isSuperAdmin() || $user->roleName->isBranchAdmin();
    }
}
