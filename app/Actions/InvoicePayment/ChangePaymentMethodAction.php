<?php

namespace App\Actions\InvoicePayment;

use App\Models\InvoicePayment;
use App\Models\PaymentMethod;
use App\Models\ProductInvoice;
use App\Models\ServiceInvoice;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Task 99 — change the payment method of an invoice or one of its payments, even after approval.
 *
 * It touches no amount, date or status: only the method, and its receipt if required. Every change
 * is logged on the **invoice** (not the payment) so its screen gathers the whole history of the
 * method in one place.
 */
class ChangePaymentMethodAction
{
    public const LOG_DESCRIPTION = 'payment method changed';

    public function handle(
        ServiceInvoice|ProductInvoice|InvoicePayment $target,
        int $paymentMethodId,
        array $receipts,
        User $by,
    ): void {
        DB::transaction(function () use ($target, $paymentMethodId, $receipts, $by) {
            $invoice = $target instanceof InvoicePayment ? $target->invoice : $target;
            $before = $target->payment_method_id;

            // ⚠️ The only exception to the "invoice_payments is insert-only" rule: the method alone
            // is corrected in place. Amount and date are never touched — correcting those is still
            // a negative payment. A negative row followed by a new one here would double the
            // collection events in the sales report for money that never moved.
            $target->forceFill(['payment_method_id' => $paymentMethodId])->save();

            $target->addReceipts($receipts);

            if ($before !== $paymentMethodId) {
                activity('invoices')
                    ->causedBy($by)
                    ->performedOn($invoice)
                    ->withProperties([
                        'payment_id' => $target instanceof InvoicePayment ? $target->id : null,
                        'old' => $before ? PaymentMethod::withTrashed()->find($before)?->name : null,
                        'new' => PaymentMethod::withTrashed()->find($paymentMethodId)?->name,
                    ])
                    ->log(self::LOG_DESCRIPTION);
            }
        });
    }
}
