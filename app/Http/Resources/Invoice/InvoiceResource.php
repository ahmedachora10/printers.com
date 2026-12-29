<?php

namespace App\Http\Resources\Invoice;

use App\Enums\InvoiceStatusEnum;
use App\Enums\InvoiceTypeEnum;
use App\Http\Resources\Expense\ExpenseResource;
use App\Http\Resources\InvoiceReturnRequest\InvoiceReturnRequestResource;
use App\Models\Branch;
use App\Models\Expense;
use App\Models\InvoicePayment;
use App\Models\ProductInvoice;
use App\Models\Refund;
use App\Models\ServiceInvoice;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Spatie\Activitylog\Models\Activity;

/**
 * Full invoice detail for the unified viewer (M13). Works for both
 * ProductInvoice and ServiceInvoice.
 *
 * @mixin ProductInvoice|ServiceInvoice
 */
class InvoiceResource extends JsonResource
{
    /**
     * Task 94: raised for the print payload, withholding internal cost figures from every role
     * without exception — the sheet reaches the customer.
     */
    private bool $hidesInternalCosts = false;

    public function withoutInternalCosts(): static
    {
        $this->hidesInternalCosts = true;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $type = $this->resource instanceof ServiceInvoice
            ? InvoiceTypeEnum::SERVICE
            : InvoiceTypeEnum::PRODUCT;

        $refundedTotal = $this->relationLoaded('refunds')
            ? round((float) $this->refunds->sum('amount'), 2)
            : 0.0;

        // Payments (deposit + later ones): collected and remaining come from the payment rows,
        // while total_amount remains the agreed price.
        $paidAmount = $this->resource->paidAmount();
        $paymentRemaining = $this->resource->remainingAmount();

        // The refundable amount is measured on what was collected, not the total —
        // CreateRefundAction's own ceiling, so the button does not offer an amount the server would
        // refuse.
        $refundableRemaining = round(max($paidAmount - $refundedTotal, 0), 2);

        $user = $request->user();
        // The invoice is passed to the permission: the accountant may not refund an approved
        // invoice (Task 42), so the button disappears automatically with no repeated condition in
        // the UI.
        $canRefund = $user !== null
            && $user->can('create', [Refund::class, $this->resource])
            && ($user->roleName->isSuperAdmin() || $user->branchId === $this->branch_id)
            && $this->status !== InvoiceStatusEnum::CANCELLED
            && $this->status !== InvoiceStatusEnum::RETURNED
            && $refundableRemaining > 0;

        // Settling a due service invoice straight from the viewer, mirroring the
        // review queue. Product invoices have no equivalent payment approval.
        $canApprovePayment = $user !== null
            && $this->resource instanceof ServiceInvoice
            && $this->status === InvoiceStatusEnum::DUE
            && $user->can('updateStatus', $this->resource);

        // The owning employee may re-edit their invoice while it is still DUE, and
        // return it (before or after approval) — but a return is blocked once the
        // invoice has been rolled into an agent payment.
        $isServiceInvoice = $this->resource instanceof ServiceInvoice;

        // The agents on the invoice: several via the pivot for a service invoice, or the single
        // row-level agent for a product invoice. Task 217: "paid" comes from the agent's ledger —
        // an agent with any of their due included in a payout.
        $paidAgentIds = $this->resource->agentCommissionEntries()->whereNotNull('agent_payment_id')->distinct()->pluck('agent_id');
        $agents = $isServiceInvoice
            ? $this->invoiceAgents->map(fn ($a) => [
                'name' => $a->agent?->name,
                'mode' => $a->discount_mode->value,
                'rebate' => (float) $a->rebate_amount,
                'lineCommission' => (float) $a->line_commission_amount,
                'discount' => (float) $a->discount_amount,
                'isRebatePaid' => $paidAgentIds->contains($a->agent_id),
            ])->values()->all()
            : ($this->agent ? [[
                'name' => $this->agent->name,
                'mode' => (float) $this->agent_rebate > 0 ? 'rebate' : 'discount',
                'rebate' => (float) $this->agent_rebate,
                'lineCommission' => 0.0,
                'discount' => (float) $this->agent_discount,
                'isRebatePaid' => $paidAgentIds->contains($this->agent_id),
            ]] : []);

        $hasSettledAgent = $paidAgentIds->isNotEmpty();

        $canRecordPayment = $user !== null && $user->can('recordPayment', $this->resource);

        // "Work delivered" — the permission alone decides, and it rules out delivered, cancelled
        // and returned ones, so no condition is repeated in the UI (Task 31).
        $canDeliver = $user !== null && $isServiceInvoice && $user->can('deliver', $this->resource);

        $canEdit = $user !== null && $user->can('update', $this->resource);

        // What is left for the accountant on an employee's invoice after the edit screen was closed
        // to them: customer data and payment method. Both buttons show here to whoever has the
        // permission — so the owning employee sees them too, and they are what the accountant needs
        // before approving.
        $canEditCustomer = $user !== null && $isServiceInvoice && $user->can('updateCustomer', $this->resource);
        // Task 99: before and after approval. An invoice settled by payments has its method on
        // their rows, so editing is offered on each row rather than on the invoice.
        $canChangePaymentMethod = $user !== null && $user->can('changePaymentMethod', $this->resource);
        $hasPaymentRows = $this->relationLoaded('payments') && $this->payments->isNotEmpty();
        $canEditPaymentMethod = $canChangePaymentMethod && ! $hasPaymentRows;
        // Task 125: the auditor views the invoice but does not download its receipts — those routes
        // are outside their group anyway, so no link that answers 403 is shown.
        $showsReceipts = ! ($user?->roleName?->isAuditor() ?? false);
        // Task 254: the employee owning the invoice opens its expenses' attachments
        // (ExpensePolicy::viewAttachment).
        $showsExpenseAttachments = $user !== null && $user->roleName?->isEmployee() && $this->user_id === $user->id;

        $canReturn = $user !== null
            && $isServiceInvoice
            && $user->can('returnInvoice', $this->resource)
            && ! $hasSettledAgent;

        return [
            'id' => $this->id,
            'type' => $type->value,
            'typeLabel' => $type->label($isServiceInvoice ? $this->lineMix() : null),
            'invoiceNumber' => $this->invoice_number,
            'createdAt' => $this->created_at?->toIso8601String(),
            'paidAt' => $this->paid_at?->toIso8601String(),
            'status' => $this->status->value,
            'statusLabel' => $this->status->label(),
            // Why the invoice was rejected, for everyone who may view it — the employee who raised
            // it above all (Task 18). Product invoices have no cancellation flow, hence no reason
            // to carry.
            'cancellationReason' => $isServiceInvoice ? $this->resource->cancellation_reason : null,
            'cancelledByName' => $isServiceInvoice ? $this->resource->cancelledBy?->name : null,
            'cancelledAt' => $isServiceInvoice ? $this->resource->cancelled_at?->toIso8601String() : null,
            'returnReason' => $isServiceInvoice ? $this->resource->return_reason : null,
            // The date the work is due to the customer — for service invoices alone; products are
            // handed over immediately.
            'deliveryAt' => $isServiceInvoice ? $this->resource->delivery_at?->toIso8601String() : null,
            'deliveryStatus' => $isServiceInvoice ? $this->resource->deliveryStatus()?->value : null,
            // The actual delivery stamp and who delivered it (Task 31).
            'deliveredAt' => $isServiceInvoice ? $this->resource->delivered_at?->toIso8601String() : null,
            'deliveredByName' => $isServiceInvoice ? $this->resource->deliveredBy?->name : null,
            'canDeliver' => $canDeliver,
            'subtotal' => (float) $this->subtotal,
            'tierDiscountPct' => (float) $this->tier_discount_pct,
            'tierDiscountAmount' => (float) $this->tier_discount_amount,
            'couponDiscount' => (float) $this->coupon_discount,
            'agentDiscount' => (float) $this->agent_discount,
            'agents' => $agents,
            'pointsRedeemed' => (int) $this->points_redeemed,
            'pointsDiscount' => (float) $this->points_discount,
            'manualDiscount' => (float) $this->manual_discount,
            'vatPct' => (float) $this->vat_pct,
            'vatAmount' => (float) $this->vat_amount,
            'totalAmount' => (float) $this->total_amount,
            // Task 93 — delivery. The polymorphic resource also serves product invoices, which have
            // no shipping columns, so every field is guarded by the invoice type and `null` means
            // "no shipping" with no row printed — nor on a service invoice without delivery:
            // shipping_fee defaults to 0, not NULL (Task 109).
            'shippingFee' => $isServiceInvoice && $this->resource->hasShipping() ? (float) $this->resource->shipping_fee : null,
            // The "delivery — …" row in the totals: the names of all the deliveries' drivers (Task
            // 170).
            'shippingProviderName' => $isServiceInvoice
                ? ($this->resource->shipments->map(fn ($s) => $s->provider?->name)->filter()->unique()->implode('، ') ?: null)
                : null,
            // Task 109: delivery data in the "details" card — one delivery per row (Task 170).
            'shipments' => $isServiceInvoice ? $this->resource->shipments->map(fn ($s) => [
                'id' => $s->id,
                'providerName' => $s->provider?->name,
                'providerPhone' => $s->provider?->phone,
                'zoneName' => $s->zone?->name,
                'distanceKm' => $s->distance_km !== null ? (float) $s->distance_km : null,
                'address' => $s->address,
                'fee' => (float) $s->fee,
                // Task 190: loaded only for whoever settles the driver's wage
                // (InvoiceController::show).
                'settlement' => $s->relationLoaded('settlement') ? $s->settlementSummary() : null,
            ])->values() : [],
            // A delivery requested after the invoice was approved and not approved by the
            // accountant yet — outside the total.
            'pendingShipments' => $isServiceInvoice && $this->resource->relationLoaded('pendingShipments')
                ? $this->resource->pendingShipments->map(fn ($s) => [
                    'id' => $s->id,
                    'providerName' => $s->provider?->name,
                    'zoneName' => $s->zone?->name,
                    'address' => $s->address,
                    'fee' => (float) $s->fee,
                    'requestedByName' => $s->requestedBy?->name,
                    'requestedAt' => $s->created_at?->toIso8601String(),
                ])->values()
                : [],
            'canRequestShipment' => $user !== null && $isServiceInvoice && $user->can('requestShipment', $this->resource),
            'canApproveShipment' => $user !== null && $isServiceInvoice && $user->can('approveShipment', $this->resource),
            'employeeCommission' => $this->resource instanceof ServiceInvoice && $this->seesCommissionOf($user, (int) $this->user_id)
                ? (float) $this->resource->employee_commission
                : null,
            'helpers' => $isServiceInvoice && $this->resource->relationLoaded('helpers')
                ? $this->resource->helpers->map(fn ($h) => [
                    'name' => $h->user?->name,
                    'serviceName' => $h->service_name,
                    // Task 200: how their share and commission were computed.
                    'shareType' => $h->share_type,
                    'shareValue' => (float) $h->share_value,
                    'shareNet' => (float) $h->share_net,
                    'commissionPct' => $this->seesCommissionOf($user, (int) $h->user_id) ? (float) $h->commission_pct : null,
                    'commission' => $this->seesCommissionOf($user, (int) $h->user_id) ? (float) $h->commission_amount : null,
                ])->values()
                : [],
            // The employee owning the invoice — whoever created it, not whoever prints it, so the
            // name stays the same whoever prints.
            'userName' => $this->user?->name,
            'customerName' => $this->customer?->full_name,
            'customerPhone' => $this->customer?->phone,
            'customerTaxNumber' => $this->customer?->tax_number ?? null,
            'paymentMethod' => $this->relationLoaded('payments')
                ? InvoicePayment::methodLabel($this->payments->map(fn (InvoicePayment $p) => $p->paymentMethod?->name), $this->paymentMethod?->name)
                : $this->paymentMethod?->name,
            // Preselects the "payment method" dialog on the invoice screen and guards the approve
            // button — the invoice's own method, not its payments'.
            'paymentMethodId' => $this->payment_method_id,
            // Invoice-level remark for the customer — distinct from the
            // per-line detail carried on InvoiceLineResource::notes.
            'notes' => $this->notes,
            // Task 95: the internal note — execution instructions or an alert, not seen by the
            // customer. Withheld from those not entitled to it by the same rule as the cost
            // figures, and removed from the print payload entirely through withoutInternalCosts().
            // Task 100: service invoices left the field for the internal thread (a separate
            // `thread` prop on the invoice screen), so it remains for products only.
            'internalNotes' => ! $isServiceInvoice && $this->showsInternalCostsTo($request) ? $this->internal_notes : null,
            'canEditInternalNotes' => ! $isServiceInvoice && $this->canEditInternalNotes($request),
            // Task 229: all receipts with their protected links.
            'receipts' => $showsReceipts ? $this->receiptUrls() : [],
            // Task 94: the line's internal figures (materials cost, employee commission, tier) are
            // withheld from those not entitled to them — one decision made here and passed to every
            // line, so no line reads its parent invoice again.
            'lines' => $this->whenLoaded('lines', fn () => $this->lines->map(
                fn ($line) => (new InvoiceLineResource($line))->showingInternalCosts($this->showsInternalCostsTo($request), $this->seesCommissionOf($user, (int) $this->user_id)),
            )->values()),
            // Task 112: loaded in InvoiceController::show() only for whoever manages expenses, and
            // never reaches printing.
            'linkedExpenses' => ! $this->hidesInternalCosts && $this->relationLoaded('expenses')
                ? $this->expenses->map(fn (Expense $expense) => [
                    'id' => $expense->id,
                    'categoryName' => $expense->category?->name,
                    'total' => (float) $expense->total,
                    // Task 187: this invoice's share of the expense (equals the total when there is
                    // no split).
                    'amount' => (float) $expense->pivot->amount,
                    'date' => $expense->date->format('d/m/Y'),
                    'paidFromLabel' => $expense->paid_from->label(),
                    // Task 157: an employee request not accepted yet — shown but not part of the
                    // total.
                    'pendingRequest' => $expense->isPendingRequest(),
                    // Task 224: approved from here as from the expenses list.
                    'canApprove' => (bool) $request->user()?->can('approve', $expense),
                    // Task 256: and so is unapproving.
                    'canUnapprove' => (bool) $request->user()?->can('unapprove', $expense),
                    // Task 254: and the employee owning the invoice opens them — viewAttachment's
                    // own condition without a query per expense, since the invoice is the link.
                    'attachments' => $showsExpenseAttachments || $request->user()?->can('view', $expense) ? ExpenseResource::attachmentLinks($expense) : [],
                ])->all()
                : [],
            'refundedTotal' => $refundedTotal,
            'refundableRemaining' => $refundableRemaining,
            'isFullyRefunded' => $refundedTotal > 0 && $refundableRemaining <= 0,
            'paidAmount' => $paidAmount,
            'paymentRemaining' => $paymentRemaining,
            // Task 182: the smallest partial payment accepted (service invoices), or null.
            'minPayment' => $this->resource instanceof ServiceInvoice ? $this->resource->minimumPayment() : null,
            'discountBase' => $this->resource->discountBase(),
            'canRecordPayment' => $canRecordPayment,
            'canDiscount' => $user !== null && $user->can('discount', $this->resource),
            'payments' => $this->whenLoaded('payments', fn () => $this->payments
                ->sortBy('paid_at')
                ->map(fn (InvoicePayment $payment) => [
                    'id' => $payment->id,
                    'amount' => (float) $payment->amount,
                    'paidAt' => $payment->paid_at?->toIso8601String(),
                    'paymentMethod' => $payment->paymentMethod?->name,
                    'paymentMethodId' => $payment->payment_method_id,
                    'recordedByName' => $payment->recordedBy?->name,
                    'notes' => $payment->notes,
                    'receipts' => $showsReceipts ? $payment->receiptUrls() : [],
                ])->values()->all()),
            // Task 99: editing each payment's method — amount and date are untouched.
            'canEditPaymentRows' => $canChangePaymentMethod && $hasPaymentRows,
            'canRefund' => $canRefund,
            'canApprovePayment' => $canApprovePayment,
            // Converted from a quotation — its reference is shown on the invoice page.
            'quotationNumber' => $this->resource->quotation?->quotation_number,
            'canEdit' => $canEdit,
            'canEditCustomer' => $canEditCustomer,
            'canEditPaymentMethod' => $canEditPaymentMethod,
            'canReturn' => $canReturn,
            // Task 135: the employee's last return request — the status badge and rejection reason;
            // Task 185: in the shape of a "return requests" row, to be approved from the invoice
            // itself.
            'returnRequest' => $isServiceInvoice && ($returnRequest = $this->resource->returnRequests()->first())
                ? (new InvoiceReturnRequestResource($returnRequest->setRelation('invoice', $this->resource)))->resolve($request)
                : null,
            'refunds' => $this->whenLoaded('refunds', fn () => $this->refunds
                ->map(fn (Refund $refund) => [
                    'id' => $refund->id,
                    'amount' => (float) $refund->amount,
                    'reason' => $refund->reason,
                    'stockReversed' => (bool) $refund->stock_reversed,
                    'userName' => $refund->user?->name,
                    // Task 140: the refund method — null for refunds from before Task 131.
                    'paymentMethodName' => $refund->paymentMethod?->name,
                    'createdAt' => $refund->created_at?->toIso8601String(),
                    // Urgent: editing or undoing it — super admin and branch manager.
                    'canRevise' => (bool) $user?->can('revise', $refund),
                    'paymentMethodId' => $refund->payment_method_id,
                    // Task 301: for whoever RefundPolicy lets open them (not the employee).
                    'receipts' => $user?->can('view', $refund) ? $refund->receiptUrls() : [],
                    'revisions' => $user?->can('view', $refund) && $refund->relationLoaded('revisions')
                        ? $refund->getRelation('revisions')->map(fn (Activity $a) => [
                            'reason' => $a->properties['reason'] ?? null,
                            'userName' => $a->causer?->name,
                            'createdAt' => $a->created_at?->toIso8601String(),
                        ])->all()
                        : [],
                ])->values()->all()),
            'branch' => Branch::printIdentity($this->branch),
        ];
    }

    /**
     * Task 94 — who sees the internal cost figures on the invoice lines?
     *
     * Reviewers (super admin, branch manager, accountant) always, and the employee owning the
     * invoice on their own only: they may be the one who typed the material cost since Task 77, and
     * it has come off their commission base since Task 7 — so they are entitled to see what was
     * deducted. No one else, and the agent portal never sees them.
     *
     * They are never printed for anyone: InvoiceController::print() removes them from the payload.
     */
    /**
     * Notes 30/10/2026 — an employee's commission (rate and amount) is seen only by themselves, the
     * branch manager and the super admin. The accountant, the auditor and the invoice owner see a
     * helper's share but not their commission.
     */
    private function seesCommissionOf(?User $user, int $earnerId): bool
    {
        // Nor printed for anyone, like the internal cost.
        return ! $this->hidesInternalCosts && $user !== null
            && ($user->roleName?->isSuperAdmin() || $user->roleName?->isBranchAdmin() || $user->id === $earnerId);
    }

    private function showsInternalCostsTo(Request $request): bool
    {
        $user = $request->user();

        if ($this->hidesInternalCosts || $user === null) {
            return false;
        }

        $role = $user->roleName;

        // Task 125: and the auditor sees what the accountant sees — reading, not editing.
        if ($role?->seesInternalCosts()) {
            return true;
        }

        return $role?->isEmployee() && (int) $this->user_id === $user->id;
    }

    /**
     * Task 95 — who writes or corrects the internal note? Whoever sees it: the reviewers and the
     * invoice owner. It stays editable **after approval** — being execution instructions rather
     * than a financial figure, it changes nothing in the invoice's amount or status. Cancelled and
     * returned ones are closed and not edited. The final word is in the policy.
     */
    private function canEditInternalNotes(Request $request): bool
    {
        return $this->showsInternalCostsTo($request)
            && $this->status !== InvoiceStatusEnum::CANCELLED
            && $this->status !== InvoiceStatusEnum::RETURNED;
    }
}
