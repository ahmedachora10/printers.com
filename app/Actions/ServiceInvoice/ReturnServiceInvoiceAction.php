<?php

namespace App\Actions\ServiceInvoice;

use App\Actions\Refund\CreateRefundAction;
use App\Actions\ServiceInvoice\Concerns\ReversesServiceInvoiceAccruals;
use App\Enums\InvoiceStatusEnum;
use App\Enums\InvoiceTypeEnum;
use App\Models\Refund;
use App\Models\ServiceInvoice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Returns a service invoice raised by an employee — the operation that replaced deleting it. The
 * invoice row is never removed: it stays visible with status RETURNED, and every accrual tied to it
 * is unwound atomically:
 *  - a settled invoice books its outstanding amount as an M14 refund, which also reverses the
 *    employee's unpaid commission (negative ledger rows only);
 *  - a due invoice books no refund — no money was ever collected — so its unpaid commission is
 *    reversed directly;
 *  - points the customer redeemed on it are restored, points it earned are clawed back, and the
 *    coupon capacity it consumed is released;
 *  - the materials it drew out of stock go back in as return_in movements — the consumed rows are
 *    never deleted, the ledger is insert-only (Task 50).
 *
 * An invoice already rolled into an agent payment is refused: that record is immutable and would be
 * left dangling.
 */
class ReturnServiceInvoiceAction
{
    use ReversesServiceInvoiceAccruals;

    public function __construct(
        private readonly CreateRefundAction $createRefund,
        private readonly ConsumeServiceMaterialsAction $consumeMaterials,
    ) {}

    public function handle(ServiceInvoice $invoice, User $actor, ?string $reason = null, ?int $paymentMethodId = null): ServiceInvoice
    {
        $this->assertReturnable($invoice);

        return DB::transaction(function () use ($invoice, $actor, $reason, $paymentMethodId) {
            $wasSettled = $invoice->status === InvoiceStatusEnum::PAID;
            $refundable = $this->refundableCollected($invoice);

            if ($refundable > 0) {
                // The refund is what reverses the unpaid commission of a settled
                // invoice (pro rata over what is left to refund), so that invoice
                // must not be reversed again below.
                $this->createRefund->handle([
                    'source_type' => InvoiceTypeEnum::SERVICE->value,
                    'invoice_id' => $invoice->id,
                    'amount' => $refundable,
                    'reason' => $reason ?: "استرجاع الفاتورة {$invoice->invoice_number}",
                    // Materials return with this refund, so its row carries the stock reversal flag
                    // and returning them is not offered again on the same invoice.
                    'reverse_stock' => true,
                    'payment_method_id' => $paymentMethodId,
                ], $actor);
            } else {
                // A full refund releases the coupon capacity itself, so it is not given back twice.
                // There is no refund here, so releasing it is this path's job alone.
                $this->releaseCoupon($invoice);
            }

            if (! $wasSettled) {
                // Due or partially paid: not approved yet, but a partially paid one had its
                // commission written when it reached the floor (Task 182), and the refund above
                // reversed only a ratio of it — here whatever still stands is reversed.
                $this->reverseUnpaidCommission($invoice);
            }

            $this->restoreRedeemedPoints($invoice);
            $this->clawBackEarnedPoints($invoice);

            // An unapproved invoice's materials were never deducted, and the function detects that
            // itself from the invoice's movements, so no status check is needed here.
            $this->consumeMaterials->restore($invoice, (int) $actor->id);

            // Task 225: the reason goes on the invoice — a due one has no refund to carry it.
            $invoice->update(['status' => InvoiceStatusEnum::RETURNED, 'return_reason' => $reason ?: null]);

            return $invoice;
        });
    }

    /**
     * Return guards — also checked when a return request is raised (Task 135), so no request is
     * raised that will never be approved.
     */
    public function assertReturnable(ServiceInvoice $invoice): void
    {
        if ($invoice->status === InvoiceStatusEnum::RETURNED) {
            throw ValidationException::withMessages([
                'status' => 'الفاتورة مُرتجعة بالفعل.',
            ]);
        }

        if ($invoice->status === InvoiceStatusEnum::CANCELLED) {
            throw ValidationException::withMessages([
                'status' => 'لا يمكن استرجاع فاتورة ملغاة.',
            ]);
        }

        if ($invoice->hasPaidAgentCommission()) {
            throw ValidationException::withMessages([
                'invoice' => 'لا يمكن استرجاع فاتورة مُدرجة ضمن دفعة مندوب.',
            ]);
        }
    }

    /**
     * What is refunded to the customer: what was actually collected from them — the invoice total
     * if paid at the sale, or the sum of its payments if a deposit was taken — minus what was
     * already refunded. Nothing was received on a due invoice, so nothing is refunded for it.
     */
    public function refundableCollected(ServiceInvoice $invoice): float
    {
        $alreadyRefunded = (float) Refund::query()
            ->where('invoice_type', $invoice->getMorphClass())
            ->where('invoice_id', $invoice->id)
            ->sum('amount');

        return max(0, round($invoice->paidAmount() - $alreadyRefunded, 2));
    }
}
