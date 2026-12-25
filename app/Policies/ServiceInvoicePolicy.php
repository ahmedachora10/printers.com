<?php

namespace App\Policies;

use App\Enums\InvoiceStatusEnum;
use App\Enums\ReturnRequestStatusEnum;
use App\Models\InvoiceMessage;
use App\Models\ServiceInvoice;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Support\Facades\DB;

class ServiceInvoicePolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->roleName->isSuperAdmin()
            || $user->roleName->isBranchAdmin()
            || $user->roleName->isEmployee()
            || $user->roleName->isAccountant()
            || $user->roleName->isAuditor();
    }

    public function view(User $user, ServiceInvoice $invoice): bool
    {
        return $this->viewAny($user)
            && ($user->roleName->isSuperAdmin() || $user->branchId === $invoice->branch_id);
    }

    public function create(User $user): bool
    {
        return $user->roleName->isSuperAdmin()
            || $user->roleName->isBranchAdmin()
            || $user->roleName->isEmployee();
    }

    /**
     * Who may open the due-invoice review queue and settle/cancel invoices.
     * Employees raise due invoices; an accountant or branch admin reviews them.
     */
    public function review(User $user): bool
    {
        return $user->roleName->isSuperAdmin()
            || $user->roleName->isBranchAdmin()
            || $user->roleName->isAccountant();
    }

    /** Task 125 — the review queues (return requests): whoever approves, and the auditor may view. */
    public function viewReviewQueue(User $user): bool
    {
        return $this->review($user) || $user->roleName->isAuditor();
    }

    public function updateStatus(User $user, ServiceInvoice $invoice): bool
    {
        return $this->review($user)
            && ($user->roleName->isSuperAdmin() || $user->branchId === $invoice->branch_id);
    }

    /**
     * Task 99 — changing the payment method, before approval and after: a cashier's mistake in the
     * method is usually found after the invoice is closed. It does not touch cancelled or returned
     * ones — their story is over. Otherwise it is the approval authority itself in any status: the
     * accountant is the one who collects and records payments, so correcting the method — on the
     * invoice or on one of its payment rows — is their job (this lifts Task 107's restriction to
     * the branch manager after closing).
     */
    public function changePaymentMethod(User $user, ServiceInvoice $invoice): bool
    {
        if (in_array($invoice->status->value, InvoiceStatusEnum::excludedFromRevenue(), true)) {
            return false;
        }

        return $this->updateStatus($user, $invoice);
    }

    /**
     * Recording a deposit or an instalment is the same authority as settling the
     * invoice outright — an accountant or branch admin in the invoice's branch —
     * and only while the invoice still awaits money.
     */
    public function recordPayment(User $user, ServiceInvoice $invoice): bool
    {
        return $this->updateStatus($user, $invoice)
            && ($invoice->status->acceptsPayment() || $invoice->owesAfterApproval());
    }

    /**
     * Delivery after the invoice is approved: requested by anyone in the branch except the auditor,
     * and added to the invoice when the accountant approves it (approveShipment).
     */
    public function requestShipment(User $user, ServiceInvoice $invoice): bool
    {
        return ($this->review($user) || $user->roleName->isEmployee())
            && ($user->roleName->isSuperAdmin() || $user->branchId === $invoice->branch_id)
            && in_array($invoice->status, [InvoiceStatusEnum::PAID, InvoiceStatusEnum::PARTIALLY_PAID], true);
    }

    public function approveShipment(User $user, ServiceInvoice $invoice): bool
    {
        return $this->updateStatus($user, $invoice) && $this->requestShipment($user, $invoice);
    }

    /**
     * The extra discount: whoever collects, and the employee on their own invoice — and their
     * discount does not bring a line's price below the service's floor
     * (ApplyInvoiceDiscountAction).
     */
    public function discount(User $user, ServiceInvoice $invoice): bool
    {
        return $invoice->status->acceptsPayment()
            && ($this->updateStatus($user, $invoice) || ($user->roleName->isEmployee() && $user->id === $invoice->user_id));
    }

    /**
     * Who may re-edit an invoice — its services, quantities, prices and the materials cost — and
     * only while it is still DUE: its owning employee, or a branch admin (or super admin) in its
     * branch correcting it before approval — Task 70. The materials cost is the case that needs it:
     * it comes off the employee's own commission base, so Task 54 bars the employee from typing it,
     * leaving the branch admin as the only one who can.
     *
     * **The accountant is deliberately out.** They review the money, not the work: on the
     * employee's invoice they may correct the customer details and name the payment method —
     * updateCustomer() and updateStatus() below — but a service, a price or a materials cost is not
     * theirs to move. Letting them edit here would let them rewrite the base of a commission they
     * then approve.
     *
     * After approval (paid or partially paid) only the branch manager and the super admin edit it —
     * like a product invoice (ProductInvoicePolicy::update) — unless it is cancelled or fully
     * returned; a partial refund does not block it (Task 285). The edit undoes what the approval
     * wrote and then writes it again (UpdateServiceInvoiceAction), and the guards for paid
     * commission, agent payouts and refunds are there.
     */
    public function update(User $user, ServiceInvoice $invoice): bool
    {
        if ($invoice->status === InvoiceStatusEnum::DUE) {
            $isOwnerEmployee = $user->roleName->isEmployee() && $user->id === $invoice->user_id;

            return $isOwnerEmployee
                || ($this->updateStatus($user, $invoice) && ! $user->roleName->isAccountant());
        }

        return ($user->roleName->isSuperAdmin()
                || ($user->roleName->isBranchAdmin() && $user->branchId === $invoice->branch_id))
            && ! in_array($invoice->status->value, InvoiceStatusEnum::excludedFromRevenue(), true);
    }

    /**
     * Who may correct the customer attached to an invoice: a reviewer on any
     * invoice in their scope, or the employee who raised it while it is still
     * DUE. What of the customer record they may actually rewrite is a separate
     * question, answered by CustomerPolicy::updateFromInvoice.
     */
    public function updateCustomer(User $user, ServiceInvoice $invoice): bool
    {
        return $this->updateStatus($user, $invoice) || $this->update($user, $invoice);
    }

    /**
     * Who may stamp "work delivered" (Task 31): whoever hands the finished work over the counter —
     * the employee who raised the invoice, or a branch admin or accountant in its branch. An
     * already-delivered, cancelled or returned invoice has nothing left to deliver, so the control
     * disappears with it.
     */
    public function deliver(User $user, ServiceInvoice $invoice): bool
    {
        $isOwnerEmployee = $user->roleName->isEmployee() && $user->id === $invoice->user_id;

        $isReviewer = ($user->roleName->isSuperAdmin()
            || $user->roleName->isBranchAdmin()
            || $user->roleName->isAccountant())
            && ($user->roleName->isSuperAdmin() || $user->branchId === $invoice->branch_id);

        return ($isOwnerEmployee || $isReviewer)
            && $invoice->delivered_at === null
            && $invoice->status !== InvoiceStatusEnum::CANCELLED
            && $invoice->status !== InvoiceStatusEnum::RETURNED;
    }

    /**
     * Task 100 — who sees the internal thread: whoever sees the invoice's internal figures (the
     * reviewers and its owner, the InvoiceResource::showsInternalCostsTo rule), plus an employee
     * who was mentioned in the thread and so became a participant. The agent is outside `view` to
     * begin with.
     */
    public function viewMessages(User $user, ServiceInvoice $invoice): bool
    {
        if (! $this->view($user, $invoice)) {
            return false;
        }

        return $this->review($user)
            || $user->id === $invoice->user_id
            || DB::table('invoice_thread_participants')->where(['user_id' => $user->id, 'service_invoice_id' => $invoice->id])->exists();
    }

    /** A closed thread is read but not written in until the branch manager reopens it. */
    public function postMessage(User $user, ServiceInvoice $invoice): bool
    {
        return $invoice->messages_closed_at === null && $this->viewMessages($user, $invoice);
    }

    /**
     * Editing and deleting messages and closing the thread: the invoice's branch manager and the
     * super admin.
     */
    public function moderateMessages(User $user, ServiceInvoice $invoice): bool
    {
        return $user->roleName->isSuperAdmin()
            || ($user->roleName->isBranchAdmin() && $user->branchId === $invoice->branch_id);
    }

    /**
     * "Done" is set by whoever sees the thread on someone else's message — not by the sender on
     * their own.
     */
    public function actionMessage(User $user, ServiceInvoice $invoice, InvoiceMessage $message): bool
    {
        return $message->user_id !== $user->id && $this->viewMessages($user, $invoice);
    }

    /**
     * The employee who raised an invoice may return it before OR after approval
     * (business rule: an accountant can never unwind an employee's invoice — they
     * cancel a due one or book a refund instead). Cancelled and already-returned
     * invoices are unwound already, so there is nothing left to return.
     */
    public function returnInvoice(User $user, ServiceInvoice $invoice): bool
    {
        return $user->roleName->isEmployee()
            && $user->id === $invoice->user_id
            && $invoice->status !== InvoiceStatusEnum::CANCELLED
            && $invoice->status !== InvoiceStatusEnum::RETURNED
            // Task 135: a single open request per invoice.
            && ! $invoice->returnRequests()->where('status', ReturnRequestStatusEnum::PENDING)->exists();
    }
}
