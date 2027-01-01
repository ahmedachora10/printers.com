<?php

namespace App\Actions\ServiceInvoice;

use App\Actions\Incentive\RecalculateIncentivePlanAction;
use App\Actions\InvoiceMessage\PostInvoiceMessageAction;
use App\Actions\Loyalty\ReverseLoyaltyForRefundAction;
use App\Actions\ServiceInvoice\Concerns\LogsAuthoredMaterialsCost;
use App\Actions\ServiceInvoice\Concerns\ReversesServiceInvoiceAccruals;
use App\Actions\ServiceInvoice\Concerns\SyncsServiceInvoiceAgents;
use App\Actions\ServiceInvoice\Concerns\SyncsServiceInvoiceShipments;
use App\Actions\ServiceInvoice\Concerns\WritesServiceInvoiceLines;
use App\Enums\InvoiceStatusEnum;
use App\Models\Branch;
use App\Models\ServiceInvoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Re-edits a service invoice in place, keeping the same invoice number and id.
 * The invoice's existing accruals are unwound first (unpaid commission
 * reversed, redeemed points restored, earned points clawed back, coupon
 * released, materials put back), then the whole invoice is recomputed from the
 * submitted data and re-persisted — and, for an approved invoice, approval's
 * effects are written again (MarkServiceInvoicePaidAction::realise). The
 * status never moves, except a partially paid invoice edited down to what was
 * collected, which completes. Who may edit which status: ServiceInvoicePolicy::update.
 */
class UpdateServiceInvoiceAction
{
    use LogsAuthoredMaterialsCost, ReversesServiceInvoiceAccruals, SyncsServiceInvoiceAgents, SyncsServiceInvoiceShipments, WritesServiceInvoiceLines;

    public function __construct(
        private readonly CalculateServiceInvoiceAction $calculator,
        private readonly PostInvoiceMessageAction $postMessage,
        private readonly MarkServiceInvoicePaidAction $markPaid,
        private readonly ConsumeServiceMaterialsAction $consumeMaterials,
        private readonly RecalculateIncentivePlanAction $recalculateIncentive,
        private readonly ReverseLoyaltyForRefundAction $reverseLoyalty,
    ) {}

    /** @param array<string, mixed> $data */
    public function handle(ServiceInvoice $invoice, array $data, array $receipts = []): ServiceInvoice
    {
        // An agent rebate already rolled into a payment would be left dangling if
        // the invoice were recomputed underneath it.
        if ($invoice->hasPaidAgentCommission()) {
            throw ValidationException::withMessages([
                'invoice' => 'لا يمكن تعديل فاتورة مُدرجة ضمن دفعة مندوب.',
            ]);
        }

        // Commission already paid to the employee does not have its row reversed
        // (reverseUnpaidCommission skips it), so writing commission again on top would pay it
        // twice.
        if ($invoice->ledgerEntries()->whereNotNull('paid_at')->exists()) {
            throw ValidationException::withMessages([
                'invoice' => 'لا يمكن تعديل فاتورة صُرفت عمولتها للموظف أو لأحد مساعديه.',
            ]);
        }

        $branchId = (int) $invoice->branch_id;
        // An approved invoice was printed as a tax invoice with its rate, so it keeps it even if
        // the branch rate changed.
        $vatPct = $invoice->status === InvoiceStatusEnum::DUE
            ? (float) Branch::findOrFail($branchId)->vat_rate_override
            : (float) $invoice->vat_pct;

        return DB::transaction(function () use ($invoice, $data, $receipts, $branchId, $vatPct) {
            // A lock preventing a refund from being recorded during the edit.
            ServiceInvoice::query()->whereKey($invoice->id)->lockForUpdate()->first();

            // Unwind the current invoice before recomputing. Restoring the
            // redeemed points first means the recomputation sees the customer's
            // real balance, so an unchanged redemption nets to zero. The
            // commission reversal keeps each row's period: the rewritten rows
            // land on the invoice's paid_at, so the month nets to the new figure.
            $this->reverseUnpaidCommission($invoice, keepEarnedAt: true);
            $this->restoreRedeemedPoints($invoice);
            $this->clawBackEarnedPoints($invoice);
            $this->releaseCoupon($invoice);
            // Before deleting the lines: return movements carry the number of the line they were
            // issued for.
            $this->consumeMaterials->restore($invoice, (int) auth()->id());
            $savedDeductions = $invoice->lines()->get()->pluck('deduct_materials', 'branch_service_id')->all();
            $invoice->lines()->delete();
            $invoice->helpers()->delete();

            // The invoice itself is excluded from the reserved points calculation, so resubmitting
            // the same number does not collide with its own reservation.
            $calc = $this->calculator->handle($data, $invoice->user, $branchId, $vatPct, $invoice, $savedDeductions);

            $previousTotal = (float) $invoice->total_amount;
            $invoice->update($calc['attributes']);
            $invoice->settleAfterEdit((int) auth()->id(), $previousTotal);
            $invoice->assertEditKeepsRefunds();

            // Task 100: what is typed in the field on edit is a new message from the editor — not a
            // replacement of what was said before.
            if (filled($data['internal_notes'] ?? null)) {
                $this->postMessage->handle($invoice, auth()->user(), $data['internal_notes']);
            }

            $invoice->addReceipts($receipts);

            $this->writeLines($invoice, $calc['lines']);
            $this->writeHelpers($invoice, $calc['helpers']);

            $this->syncShipments($invoice, $calc['shipments']);
            $this->logAuthoredMaterialsCost($invoice, $calc['lines']);
            $this->syncInvoiceAgents($invoice, $calc['agents']);

            if ($calc['coupon']) {
                $calc['coupon']->increment('used_count');
            }

            // Due and partially paid: no commission, deducted points or materials yet — they await
            // approval. A paid one has what its approval wrote reapplied.
            if ($invoice->status === InvoiceStatusEnum::PAID) {
                $this->markPaid->realise($invoice);
                // Task 285: commission and incentives subtract refunds by themselves; points do
                // not.
                $this->reverseLoyalty->reapply($invoice);
            } elseif ($invoice->status === InvoiceStatusEnum::PARTIALLY_PAID) {
                // Task 191: the commission reversed above is written with the edited figures at the
                // collected ratio, each payment on its date.
                $this->syncCommissionLedger($invoice, now());

                // The product line was issued with the deposit and returned above — it is issued
                // with the edited lines.
                $this->consumeMaterials->consume($invoice, (int) auth()->id(), productLinesOnly: true);

                $this->recalculateIncentive->refreshForInvoice($invoice);
            }

            return $invoice->refresh();
        });
    }
}
