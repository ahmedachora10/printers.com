<?php

namespace App\Actions\Loyalty;

use App\Enums\LoyaltyTransactionTypeEnum;
use App\Models\CustomerBranch;
use App\Models\LoyaltyTransaction;
use App\Models\ProductInvoice;
use App\Models\ServiceInvoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Actually deducts the invoice's points from the customer's balance: locks the customer row,
 * rechecks the balance (the last guard against two concurrent redemptions), then decreases it,
 * writes a single immutable redemption row (negative points), and stamps the invoice with
 * points_redeemed_at.
 *
 * Called only at the moment the invoice is **approved**: from MarkServiceInvoicePaidAction when the
 * accountant approves a service invoice, from RecordInvoicePaymentAction when a product invoice is
 * fully settled, and from the creation path when an invoice is created already paid. A due
 * invoice's points stay reserved (see ResolveAvailablePointsAction) until approval. The stamp makes
 * the call idempotent however many paths lead here.
 */
class RedeemLoyaltyPointsAction
{
    public function handle(ProductInvoice|ServiceInvoice $invoice): ?LoyaltyTransaction
    {
        $points = (int) $invoice->points_redeemed;

        if ($points <= 0 || $invoice->customer_id === null || $invoice->points_redeemed_at !== null) {
            return null;
        }

        return DB::transaction(function () use ($invoice, $points) {
            $account = CustomerBranch::lockFor($invoice->customer_id, (int) $invoice->branch_id);

            if (! $account || $account->points_balance < $points) {
                $available = (int) ($account?->points_balance ?? 0);

                throw ValidationException::withMessages([
                    'redeem_points' => "رصيد نقاط العميل لم يعد كافياً لخصم النقاط المسجَّلة على الفاتورة (المطلوب {$points}، المتاح {$available}). عدّل الفاتورة بنقاطٍ أقل ثم اعتمدها.",
                ]);
            }

            $account->update(['points_balance' => $account->points_balance - $points]);

            // Stamp the moment of deduction: from here on the points are deducted rather than
            // reserved, which is also how cancellation/return knows it has to give them back.
            $invoice->forceFill(['points_redeemed_at' => now()])->save();

            return $account->record([
                'invoice_id' => $invoice->id,
                'invoice_type' => $invoice->getMorphClass(),
                'type' => LoyaltyTransactionTypeEnum::Redeem,
                'points' => -$points,
            ]);
        });
    }
}
