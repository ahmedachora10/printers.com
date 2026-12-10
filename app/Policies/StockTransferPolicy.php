<?php

namespace App\Policies;

use App\Enums\StockTransferStatusEnum;
use App\Models\StockTransfer;
use App\Models\User;

/**
 * كل خطوة لمدير الفرع أو محاسبه في الطرف الذي يملكها: المستلم يطلب ويستلم
 * ويلغي طلبه، والمرسل يعتمد ويسلّم أو يرفض. مدير النظام يطّلع على الكل.
 */
class StockTransferPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->roleName->isSuperAdmin() || $this->branchStaff($user);
    }

    public function create(User $user): bool
    {
        return $this->branchStaff($user);
    }

    public function ship(User $user, StockTransfer $transfer): bool
    {
        return $transfer->status === StockTransferStatusEnum::REQUESTED && $this->of($user, $transfer->from_branch_id);
    }

    public function receive(User $user, StockTransfer $transfer): bool
    {
        return $transfer->status === StockTransferStatusEnum::IN_TRANSIT && $this->of($user, $transfer->to_branch_id);
    }

    public function cancel(User $user, StockTransfer $transfer): bool
    {
        return $transfer->status === StockTransferStatusEnum::REQUESTED && $this->of($user, $transfer->to_branch_id);
    }

    private function branchStaff(User $user): bool
    {
        return $user->roleName->isBranchAdmin() || $user->roleName->isAccountant();
    }

    private function of(User $user, int $branchId): bool
    {
        return $this->branchStaff($user) && (int) $user->branchId === $branchId;
    }
}
