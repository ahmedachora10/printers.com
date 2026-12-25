<?php

namespace App\Policies;

use App\Enums\InvoiceStatusEnum;
use App\Models\ProductInvoice;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class ProductInvoicePolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->roleName->isSuperAdmin()
            || $user->roleName->isBranchAdmin()
            || $user->roleName->isAccountant()
            || $user->roleName->isAuditor();
    }

    public function view(User $user, ProductInvoice $invoice): bool
    {
        return $this->viewAny($user)
            && ($user->roleName->isSuperAdmin() || $user->branchId === $invoice->branch_id);
    }

    public function create(User $user): bool
    {
        return $user->roleName->isSuperAdmin()
            || $user->roleName->isBranchAdmin()
            || $user->roleName->isAccountant();
    }

    /**
     * Recording a deposit or an instalment on a product invoice: whoever may
     * raise one in this branch, and only while the invoice still awaits money.
     */
    public function recordPayment(User $user, ProductInvoice $invoice): bool
    {
        return $this->create($user)
            && ($user->roleName->isSuperAdmin() || $user->branchId === $invoice->branch_id)
            && $invoice->status->acceptsPayment();
    }

    /**
     * The extra discount is the collection authority itself — the employee does not see product
     * invoices.
     */
    public function discount(User $user, ProductInvoice $invoice): bool
    {
        return $this->recordPayment($user, $invoice);
    }

    /**
     * Editing the whole invoice — for the branch manager in their branch and the super admin, due
     * or paid. Not a cancelled or returned one, nor one whose agent's rebate went into a payout. A
     * partial refund does not block it (Task 285); its limits are in
     * HasInvoicePayments::assertEditKeepsRefunds.
     */
    public function update(User $user, ProductInvoice $invoice): bool
    {
        return ($user->roleName->isSuperAdmin()
                || ($user->roleName->isBranchAdmin() && $user->branchId === $invoice->branch_id))
            && ! in_array($invoice->status->value, InvoiceStatusEnum::excludedFromRevenue(), true)
            && ! $invoice->hasPaidAgentCommission();
    }

    /**
     * Task 99 — changing the payment method after the sale, unless it is cancelled or returned. It
     * is for whoever issues product invoices in its branch, whatever its status: the accountant is
     * the one who collects, so correcting the method — on the invoice or on one of its payment rows
     * — is their job (this lifts Task 107's restriction to the branch manager after closing).
     */
    public function changePaymentMethod(User $user, ProductInvoice $invoice): bool
    {
        if (in_array($invoice->status->value, InvoiceStatusEnum::excludedFromRevenue(), true)) {
            return false;
        }

        return $this->create($user)
            && ($user->roleName->isSuperAdmin() || $user->branchId === $invoice->branch_id);
    }
}
