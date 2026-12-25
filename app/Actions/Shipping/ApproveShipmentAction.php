<?php

namespace App\Actions\Shipping;

use App\Actions\Incentive\RecalculateIncentivePlanAction;
use App\Enums\InvoiceStatusEnum;
use App\Models\InvoicePayment;
use App\Models\ServiceInvoice;
use App\Models\ServiceInvoiceShipment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The accountant approves a delivery requested after the invoice was approved: its fee is added to
 * the invoice as an outstanding amount, collected later through "record payment" — immediately at
 * the branch or when the driver brings it back.
 *
 * The fee enters the total and VAT only, at the invoice's VAT rate: it is outside every commission,
 * points and rebate base (Task 93), so nothing approval wrote is recomputed.
 *
 * A paid invoice stays "paid": turning it back to "partially paid" would make its last payment
 * approve it again and write the commission twice. Its remainder is read from the payment rows
 * (owesAfterApproval).
 */
class ApproveShipmentAction
{
    public function __construct(private readonly RecalculateIncentivePlanAction $recalculateIncentive) {}

    public function handle(ServiceInvoiceShipment $shipment, User $actor): void
    {
        DB::transaction(function () use ($shipment, $actor) {
            $invoice = ServiceInvoice::query()->whereKey($shipment->service_invoice_id)->lockForUpdate()->firstOrFail();
            $shipment->refresh();

            if (! $shipment->isPending()) {
                throw ValidationException::withMessages(['shipment' => 'طلب التوصيل هذا اعتُمد مسبقاً.']);
            }

            if (! in_array($invoice->status, [InvoiceStatusEnum::PAID, InvoiceStatusEnum::PARTIALLY_PAID], true)) {
                throw ValidationException::withMessages(['shipment' => 'لا يُضاف توصيلٌ إلا لفاتورة معتمدة.']);
            }

            $fee = round((float) $shipment->fee, 2);

            if ($fee > 0) {
                $this->recordWhatWasCollected($invoice, $actor);

                $total = round((float) $invoice->total_amount + $fee, 2);
                $net = round($total / (1 + (float) $invoice->vat_pct / 100), 2);

                $invoice->update([
                    'shipping_fee' => round((float) $invoice->shipping_fee + $fee, 2),
                    'total_amount' => $total,
                    'vat_amount' => round($total - $net, 2),
                ]);

                // The achieved amount reads total_amount, and delivery has been part of it since
                // the POS.
                $this->recalculateIncentive->refreshForInvoice($invoice);
            }

            $shipment->forceFill(['approved_at' => now()])->save();
        });
    }

    /**
     * An invoice paid at the sale without payment rows has its total as its implicit collected
     * amount (paidAmount), so raising the total would make the fee count as collected. What was
     * collected is written as a row with its paid day, method and receipt — so not a riyal moves in
     * any report — and the fee then remains outstanding.
     */
    private function recordWhatWasCollected(ServiceInvoice $invoice, User $actor): void
    {
        if ($invoice->status !== InvoiceStatusEnum::PAID || $invoice->payments()->exists()) {
            return;
        }

        $payment = $invoice->payments()->create([
            'branch_id' => $invoice->branch_id,
            'payment_method_id' => $invoice->payment_method_id,
            'amount' => round((float) $invoice->total_amount, 2),
            'paid_at' => $invoice->paid_at,
            'recorded_by' => $actor->id,
            'notes' => 'المحصَّل عند اعتماد الفاتورة',
        ]);

        $invoice->getMedia(ServiceInvoice::RECEIPT_COLLECTION)->each->copy($payment, InvoicePayment::RECEIPT_COLLECTION);
    }
}
