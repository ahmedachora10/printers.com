<?php

namespace App\Policies;

use App\Enums\InvoiceStatusEnum;
use App\Models\ProductInvoice;
use App\Models\Refund;
use App\Models\ServiceInvoice;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class RefundPolicy
{
    use HandlesAuthorization;

    /**
     * Refunds are handled by branch management and accountants
     * (holders of the `process-refund` permission).
     */
    public function viewAny(User $user): bool
    {
        return $user->roleName->isSuperAdmin()
            || $user->roleName->isBranchAdmin()
            || $user->roleName->isAccountant()
            || $user->roleName->isAuditor();
    }

    public function view(User $user, Refund $refund): bool
    {
        return $this->viewAny($user)
            && ($user->roleName->isSuperAdmin() || $user->branchId === $refund->branch_id);
    }

    /**
     * Creating a refund. The accountant is barred from it **once the invoice is approved** (Task
     * 42): as soon as the invoice is paid, giving money back becomes a management decision for the
     * branch manager, and the owning employee keeps the separate "return invoice" button
     * (ServiceInvoicePolicy::returnInvoice), which was not touched.
     *
     * Task 199: a partially paid one is treated the same — it is returned by the employee's request
     * and the accountant's approval.
     *
     * Called without an invoice from the general /refunds screen, so entry is allowed and each
     * invoice is then checked separately on save — hence $invoice is optional.
     */
    public function create(User $user, ProductInvoice|ServiceInvoice|null $invoice = null): bool
    {
        // Task 125: the auditor views refunds and does not create them.
        if (! $this->viewAny($user) || $user->roleName->isAuditor()) {
            return false;
        }

        if ($invoice === null || ! $user->roleName->isAccountant()) {
            return true;
        }

        return ! in_array($invoice->status, [InvoiceStatusEnum::PAID, InvoiceStatusEnum::PARTIALLY_PAID], true);
    }

    /**
     * Urgent (16/12/2026): editing or undoing a recorded refund — for the super admin, and for the
     * branch manager in their branch. Not the accountant or the auditor.
     */
    public function revise(User $user, Refund $refund): bool
    {
        return $user->roleName->isSuperAdmin()
            || ($user->roleName->isBranchAdmin() && $user->branchId === $refund->branch_id);
    }
}
