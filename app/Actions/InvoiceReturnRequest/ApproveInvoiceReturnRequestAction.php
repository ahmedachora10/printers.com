<?php

namespace App\Actions\InvoiceReturnRequest;

use App\Actions\Refund\CreateRefundAction;
use App\Actions\ServiceInvoice\ReturnServiceInvoiceAction;
use App\Enums\InvoiceTypeEnum;
use App\Enums\ReturnRequestStatusEnum;
use App\Models\InvoiceReturnRequest;
use App\Models\Refund;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Task 135 — approval and execution are one click: the approver picks the refund method and the
 * existing return runs as is (returned status, a refund with its method, reversal of unpaid
 * commission, loyalty and materials), and the request is linked to its refund.
 */
class ApproveInvoiceReturnRequestAction
{
    public function __construct(
        private readonly ReturnServiceInvoiceAction $returnInvoice,
        private readonly CreateRefundAction $createRefund,
    ) {}

    /**
     * $amount below what was collected = a partial refund through the branch manager's own refund
     * path: the invoice stays in force, commission and loyalty are reversed proportionally and
     * materials do not return. Empty or the full collected amount = the full return.
     */
    public function handle(InvoiceReturnRequest $request, User $actor, ?int $paymentMethodId, ?float $amount = null, array $receipts = []): InvoiceReturnRequest
    {
        return DB::transaction(function () use ($request, $actor, $paymentMethodId, $amount, $receipts) {
            $request = $request->lockPending();

            $invoice = $request->invoice;
            $refunds = Refund::query()
                ->where('invoice_type', $invoice->getMorphClass())
                ->where('invoice_id', $invoice->id);
            $lastRefundId = (int) (clone $refunds)->max('id');

            if ($amount !== null && round($amount, 2) < $this->returnInvoice->refundableCollected($invoice)) {
                $this->createRefund->handle([
                    'source_type' => InvoiceTypeEnum::SERVICE->value,
                    'invoice_id' => $invoice->id,
                    'amount' => $amount,
                    'reason' => $request->reason ?: "استرجاع جزئي للفاتورة {$invoice->invoice_number}",
                    'payment_method_id' => $paymentMethodId,
                ], $actor);
            } else {
                $this->returnInvoice->handle($invoice, $actor, $request->reason, $paymentMethodId);
            }

            // The refund the return has just written — null if there was nothing left to refund.
            $refundId = $refunds->where('id', '>', $lastRefundId)->value('id');

            // Task 213: the receipt goes on the resulting refund, partial or full.
            if ($receipts && $refundId) {
                Refund::find($refundId)->addReceipts($receipts);
            }

            $request->update([
                'status' => ReturnRequestStatusEnum::COMPLETED,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'refund_id' => $refundId,
            ]);

            return $request;
        });
    }
}
