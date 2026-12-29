<?php

namespace App\Http\Resources\Invoice;

use App\Enums\DeliveryStatusEnum;
use App\Enums\InvoiceStatusEnum;
use App\Enums\InvoiceTypeEnum;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A single row of the unified invoices list (M13). Wraps a stdClass row
 * produced by the UNION query in InvoiceController::index.
 *
 * @property int|string $id
 * @property string $type
 * @property string $status
 * @property string $invoice_number
 * @property string $total_amount
 * @property string|null $paid_amount
 * @property int|null $customer_id
 * @property string|null $customer_name
 * @property string|null $customer_phone
 * @property string|null $customer_tax_number
 * @property string|null $employee_name
 * @property string|null $service_name
 * @property string|null $line_mix
 * @property string|null $created_at
 * @property int|null $user_id
 * @property string|null $branch_name
 * @property string|null $cancellation_reason
 * @property string|null $delivery_at
 * @property string|null $delivered_at
 * @property int|null $payment_method_id
 * @property string|null $payment_method_name
 * @property bool|int|null $payment_requires_attachment
 * @property int|string|null $receipt_count
 * @property int|string|null $pending_return_requests
 * @property int|null $unread_messages
 * @property string|null $materials_total
 * @property string|null $earned_commission
 */
class InvoiceListResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $type = InvoiceTypeEnum::from($this->type);
        $status = InvoiceStatusEnum::from($this->status);

        // Owner-employee controls, mirroring ServiceInvoicePolicy. The list can't
        // know the agent-payment guard, so an edit/return opens the invoice where
        // the server has the final, guard-aware say.
        $user = $request->user();
        $isOwnerEmployee = $user !== null
            && $type === InvoiceTypeEnum::SERVICE
            && $user->roleName->isEmployee()
            && (int) $this->user_id === $user->id;

        // A reviewer of service invoices — branch admin, accountant or super admin. They edit the
        // customer inline (invoices.service.update-customer) and, since Task 70, the due invoice
        // itself. Never employees. The server keeps the final, policy-aware say on either update.
        $isReviewer = $user !== null
            && $type === InvoiceTypeEnum::SERVICE
            && ($user->roleName->isSuperAdmin() || $user->roleName->isBranchAdmin() || $user->roleName->isAccountant());

        $canEditCustomer = $isReviewer;

        // Whoever opens the full edit screen: a reviewer unless an accountant. Services, prices and
        // materials cost are not for the accountant — only customer data and payment method, each
        // with its own button. Mirrors ServiceInvoicePolicy::update.
        $isFullEditor = $isReviewer && ! $user->roleName->isAccountant();

        // Who may stamp "work delivered" from the list, mirroring ServiceInvoicePolicy::deliver —
        // the owning employee or a reviewer, on a service invoice that is still live and not
        // delivered yet. The list row is a raw union record, not a model, hence the repetition.
        $canDeliver = $type === InvoiceTypeEnum::SERVICE
            && ($isOwnerEmployee || $isReviewer)
            && $this->delivered_at === null
            && $status !== InvoiceStatusEnum::CANCELLED
            && $status !== InvoiceStatusEnum::RETURNED;

        // The quick approve button (Task 88): mirrors the middleware on invoices.service.pay and
        // the status ServiceInvoiceController::markPaid accepts. A partially paid one is
        // deliberately excluded — it is closed by recording a payment for the remainder, not by a
        // blanket approval, and the controller explicitly refuses it. The final decision stays with
        // the policy on the server.
        $canApprove = $isReviewer && $status === InvoiceStatusEnum::DUE;

        return [
            'id' => (int) $this->id,
            'type' => $type->value,
            // Task 314: colours the badge like its label — a service invoice may hold products only.
            'lineMix' => $this->line_mix,
            'typeLabel' => match ($this->line_mix) {
                'all' => 'فاتورة منتجات',
                'some' => 'فاتورة خدمات ومنتجات',
                default => $type->label(),
            },
            'serviceNames' => $this->service_name !== null && $this->service_name !== ''
                ? array_values(array_filter(array_map('trim', explode(',', $this->service_name))))
                : [],
            'invoiceNumber' => $this->invoice_number,
            'totalAmount' => (float) $this->total_amount,
            // What was collected and what the customer still owes. An invoice paid at the sale
            // carries no payment rows, so its collected amount is its total; and nothing is owed on
            // a cancelled/returned one.
            'paidAmount' => $this->collectedAmount($status),
            'remainingAmount' => $this->remainingAmount($status),
            // What was refunded on the invoice. A full refund flips the status to "returned", while
            // a partial one leaves the invoice standing — and this figure is what shows it has a
            // refund instead of passing silently.
            'refundedAmount' => round((float) $this->refunded_amount, 2),
            // Task 173: for reviewers only (the InvoiceResource::showsInternalCostsTo rule), and
            // null for product invoices, so "—" is shown.
            'materialsTotal' => $this->when(
                (bool) $user?->roleName?->seesInternalCosts(),
                fn () => $type === InvoiceTypeEnum::SERVICE ? round((float) $this->materials_total, 2) : null,
            ),
            // Task 293: the commission earned by what was collected so far; null for product invoices.
            'commission' => $this->when(
                (bool) $user?->roleName?->seesListedCommission(),
                fn () => $type === InvoiceTypeEnum::SERVICE ? round((float) $this->earned_commission, 2) : null,
            ),
            // Task 148: the "return request — under review" badge in the list.
            'hasPendingReturnRequest' => (int) $this->pending_return_requests > 0,
            'status' => $status->value,
            'statusLabel' => $status->label(),
            // Feeds the tooltip on the "cancelled" badge so the employee sees why their invoice was
            // rejected without opening it (Task 18).
            'cancellationReason' => $this->cancellation_reason,
            'customerId' => $this->customer_id !== null ? (int) $this->customer_id : null,
            'customerName' => $this->customer_name,
            'customerPhone' => $this->customer_phone,
            'customerTaxNumber' => $this->customer_tax_number,
            'employeeName' => $this->employee_name,
            // Every other role is already locked to a single branch, so the column
            // would carry no information for them — omit it entirely.
            'branchName' => $this->when(
                $user !== null && $user->roleName->isSuperAdmin(),
                fn () => $this->branch_name,
            ),
            'createdAt' => $this->created_at,
            // The work delivery date and its status (delivered / overdue / today / upcoming) —
            // service invoices only. The row comes from a raw union query, so the date is a string
            // converted here.
            'deliveryAt' => $this->delivery_at,
            'deliveredAt' => $this->delivered_at,
            'deliveryStatus' => DeliveryStatusEnum::forInvoice(
                $this->delivered_at !== null ? CarbonImmutable::parse($this->delivered_at) : null,
                $this->delivery_at !== null ? CarbonImmutable::parse($this->delivery_at) : null,
                $status,
            )?->value,
            // The quick "work delivered" button on the list row. The row is raw, not a model, so
            // ServiceInvoicePolicy::deliver's conditions are repeated here; the server keeps the
            // final decision on press.
            'canDeliver' => $canDeliver,
            // Task 70: a pending invoice is edited by its owning employee or the branch manager —
            // mirroring ServiceInvoicePolicy::update. The accountant is left with editing customer
            // data here (canEditCustomer), not the invoice itself.
            'canEdit' => (($isOwnerEmployee || $isFullEditor) && $status === InvoiceStatusEnum::DUE)
                // And in any status, for both types: the branch manager and super admin — a mirror
                // of update in both policies except for the agent payout and paid commission
                // guards.
                || (($user?->roleName->isSuperAdmin() || $user?->roleName->isBranchAdmin())
                    && ! in_array($status->value, InvoiceStatusEnum::excludedFromRevenue(), true)),
            'canReturn' => $isOwnerEmployee
                && $status !== InvoiceStatusEnum::CANCELLED
                && $status !== InvoiceStatusEnum::RETURNED,
            // The owner of an already-returned invoice still sees the control,
            // disabled — so the row reads as "returned", not as "not yours".
            'returnLocked' => $isOwnerEmployee && $status === InvoiceStatusEnum::RETURNED,
            'canEditCustomer' => $canEditCustomer,
            // The payment method in the list (Task 88) — "—" in the UI when absent.
            'paymentMethodName' => $this->payment_method_name,
            'canApprove' => $canApprove,
            // What the invoice lacks before it can be approved, so the user is taken to its screen
            // with a message naming what is missing instead of the request failing silently. A
            // materials shortage is not among them: it is only known by attempting approval, and
            // has an acknowledgement dialog on the invoice screen.
            'approveBlockedReason' => $canApprove ? $this->approveBlockedReason() : null,
            // Task 100: unread internal thread messages — set by the controller after pagination.
            'unreadMessages' => (int) ($this->unread_messages ?? 0),
        ];
    }

    /**
     * The two approval guards that can be read from the list row: the saved payment method (Task
     * 59) and the transfer receipt when the method requires it. Mirrors
     * ServiceInvoiceController::assertPaymentMethodChosen and assertReceiptAttached.
     */
    private function approveBlockedReason(): ?string
    {
        if ($this->payment_method_id === null) {
            return 'method';
        }

        if ($this->payment_requires_attachment && (int) $this->receipt_count === 0) {
            return 'receipt';
        }

        return null;
    }

    /**
     * What was collected on the invoice: the sum of its payments if any, otherwise its total if it
     * is paid. `paid_amount` comes from the union query as the sum of invoice_payments rows.
     */
    private function collectedAmount(InvoiceStatusEnum $status): float
    {
        $collected = round((float) $this->paid_amount, 2);

        if ($collected > 0.0) {
            return $collected;
        }

        return $status === InvoiceStatusEnum::PAID ? round((float) $this->total_amount, 2) : 0.0;
    }

    /**
     * What the customer still owes — zero for a cancelled or returned invoice, since nothing is
     * owed on it.
     */
    private function remainingAmount(InvoiceStatusEnum $status): float
    {
        if ($status === InvoiceStatusEnum::CANCELLED || $status === InvoiceStatusEnum::RETURNED) {
            return 0.0;
        }

        return round(max((float) $this->total_amount - $this->collectedAmount($status), 0), 2);
    }
}
