<?php

namespace App\Policies;

use App\Models\CardType;
use App\Models\User;

/**
 * Task 243 — the expense categories rule: the branch manager adds their branch's types and edits
 * those scoped to their branch alone; general ones and those shared between branches are the super
 * admin's.
 */
class CardTypePolicy
{
    public function create(User $user): bool
    {
        return $user->roleName->isSuperAdmin()
            || ($user->roleName->isBranchAdmin() && $user->branchId !== null);
    }

    public function update(User $user, CardType $cardType): bool
    {
        return $user->roleName->isSuperAdmin()
            || ($user->roleName->isBranchAdmin() && $cardType->isOwnedBy($user->branchId));
    }

    public function delete(User $user, CardType $cardType): bool
    {
        return $this->update($user, $cardType);
    }
}
