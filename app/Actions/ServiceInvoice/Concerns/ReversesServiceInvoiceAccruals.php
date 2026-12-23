<?php

namespace App\Actions\ServiceInvoice\Concerns;

use App\Actions\Coupon\ReleaseCouponCapacity;
use App\Enums\CommissionSourceTypeEnum;
use App\Enums\LoyaltyTransactionTypeEnum;
use App\Models\CommissionLedger;
use App\Models\CustomerBranch;
use App\Models\LoyaltyConfig;
use App\Models\LoyaltyTransaction;
use App\Models\ProductInvoice;
use App\Models\ServiceInvoice;

/**
 * Unwinds the accruals a service invoice created, using the immutable-ledger
 * pattern (reversals are new offsetting rows, never updates/deletes). Shared by
 * cancel, edit and return. Call each helper inside the surrounding transaction.
 */
trait ReversesServiceInvoiceAccruals
{
    /**
     * Reverse what still stands of the invoice's unpaid commission, one negative
     * offsetting row per line (and helper). Paid commission is left untouched.
     * Netting per line matters since task 182: commission written at a partial
     * payment can already carry reversals (a discount re-pricing it, a partial
     * refund), and reversing its positive row again would push it below zero —
     * which PayCommissionAction would then deduct from the employee's pay.
     * $keepEarnedAt dates each reversal on its row's own earned_at (an edit
     * that rewrites the rows in the same period) instead of now (a return).
     */
    protected function reverseUnpaidCommission(ServiceInvoice $invoice, bool $keepEarnedAt = false): void
    {
        // صفوف صاحب الفاتورة ومساعديها معاً.
        foreach ($invoice->unpaidLedgerByLine() as $rows) {
            $net = round((float) $rows->sum('amount'), 2);

            if ($net <= 0) {
                continue;
            }

            $entry = $rows->where('amount', '>', 0)->last();

            CommissionLedger::create([
                'user_id' => $entry->user_id,
                'branch_id' => $entry->branch_id,
                'invoice_line_id' => $entry->invoice_line_id,
                'invoice_line_type' => $entry->invoice_line_type,
                'amount' => -$net,
                'is_tahazir' => $entry->is_tahazir,
                'tier_applied' => $entry->tier_applied,
                'source_type' => CommissionSourceTypeEnum::STANDARD,
                'earned_at' => $keepEarnedAt ? $entry->earned_at : now(),
            ]);
        }
    }

    /**
     * Give back the points the customer redeemed on this invoice — but only if
     * they were actually taken. النقاط لا تُخصم إلا عند الاعتماد، فالفاتورة التي
     * لم تُعتمد نقاطُها محجوزة لا مخصومة: إلغاؤها يحرّر الحجز من تلقاء نفسه (الحجز
     * مشتقٌّ من حالة الفاتورة) فلا حركة تُكتب ولا رصيد يتغيّر. أما المختومة
     * بـ points_redeemed_at — المعتمَدة، وكذلك كل فاتورة أُنشئت قبل هذا التغيير —
     * فتُردّ نقاطها بتعديل يدوي موجب، ويُرفع الختم فلا تُردّ مرتين. ويُردّ الصافي:
     * ما ردّه مرتجعٌ جزئي قبلُ لا يُردّ ثانيةً.
     */
    protected function restoreRedeemedPoints(ProductInvoice|ServiceInvoice $invoice): void
    {
        if ((int) $invoice->points_redeemed <= 0 || $invoice->customer_id === null || $invoice->points_redeemed_at === null) {
            return;
        }

        $rows = LoyaltyTransaction::query()
            ->where('invoice_id', $invoice->id)
            ->where('invoice_type', $invoice->getMorphClass());
        // المرجع ختمُ الفاتورة ورقمُها؛ والصفوف تزيد عليه بما خصمته تعديلاتٌ سابقة.
        $taken = max((int) $invoice->points_redeemed, -(int) (clone $rows)->where('type', LoyaltyTransactionTypeEnum::Redeem)->sum('points'));
        $points = $taken - (int) $rows
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('type', LoyaltyTransactionTypeEnum::ManualAdjust)->where('points', '>', 0))
                ->orWhere(fn ($q) => $q->where('type', LoyaltyTransactionTypeEnum::RefundReversal)->where('points', '<', 0)))
            ->sum('points');

        if ($points <= 0) {
            $invoice->forceFill(['points_redeemed_at' => null])->save();

            return;
        }

        $account = CustomerBranch::lockFor($invoice->customer_id, (int) $invoice->branch_id);

        if (! $account) {
            return;
        }

        $account->update(['points_balance' => $account->points_balance + $points]);
        $invoice->forceFill(['points_redeemed_at' => null])->save();

        $account->record([
            'invoice_id' => $invoice->id,
            'invoice_type' => $invoice->getMorphClass(),
            'type' => LoyaltyTransactionTypeEnum::ManualAdjust,
            'points' => $points,
            'notes' => "استرجاع نقاط بعد إلغاء/استرجاع الفاتورة {$invoice->invoice_number}",
        ]);
    }

    /**
     * Claw back points the customer *earned* on this (paid) invoice when it is
     * returned: subtract them from the balance (never below zero) and roll back
     * the gross spend they added — the same measure the earn added. The tier is
     * then re-derived from the reduced spend, so a return that drops a customer
     * below a threshold drops the tier with it. The reversal is recorded as an
     * immutable negative manual adjustment.
     */
    protected function clawBackEarnedPoints(ProductInvoice|ServiceInvoice $invoice): void
    {
        if ($invoice->customer_id === null) {
            return;
        }

        $earned = (int) LoyaltyTransaction::query()
            ->where('invoice_id', $invoice->id)
            ->where('invoice_type', $invoice->getMorphClass())
            // صافي المكتسب: ما سُحب قبلُ (مرتجعٌ جزئي، أو تعديلٌ سابق لفاتورة
            // منتجات) لا يُسحب مرة ثانية، وما أعاده التراجعُ عن مرتجع يُسحب.
            ->where(fn ($q) => $q->where('type', LoyaltyTransactionTypeEnum::Earn)
                ->orWhere(fn ($q) => $q->where('type', LoyaltyTransactionTypeEnum::ManualAdjust)->where('points', '<', 0))
                ->orWhere(fn ($q) => $q->where('type', LoyaltyTransactionTypeEnum::RefundReversal)->where('points', '>', 0)))
            ->sum('points');

        if ($earned <= 0) {
            return;
        }

        $account = CustomerBranch::lockFor($invoice->customer_id, (int) $invoice->branch_id);

        if (! $account) {
            return;
        }

        $removed = min($earned, $account->points_balance);
        // يُطرح بالمقياس نفسه الذي أُضيف به (تاسك 93): صافياً من رسم التوصيل،
        // وإلا سحب الإرجاعُ من إنفاق العميل مالاً لم يُضَف إليه قطّ. وصافياً مما
        // طرحته مرتجعاتها (تاسك 285)، فلا يُطرح مرتين.
        $refunded = (float) $invoice->refunds()->sum('amount') - (float) $invoice->refunds()->sum('shipping_refunded');
        $newSpend = max(0, round((float) $account->cumulative_spend
            - ((float) $invoice->total_amount - $invoice->shippingFee() - $refunded), 2));

        $account->update([
            'points_balance' => $account->points_balance - $removed,
            'cumulative_spend' => $newSpend,
            'tier' => LoyaltyConfig::forBranch($account->branch_id)->tierForSpend($newSpend),
        ]);

        $account->record([
            'invoice_id' => $invoice->id,
            'invoice_type' => $invoice->getMorphClass(),
            'type' => LoyaltyTransactionTypeEnum::ManualAdjust,
            'points' => -$removed,
            'notes' => "سحب نقاط مكتسبة بعد استرجاع الفاتورة {$invoice->invoice_number}",
        ]);
    }

    /**
     * Give back a coupon's capacity when its invoice is unwound. القاعدة نفسها
     * يستدعيها مرتجع المحاسب، فتعيش في ReleaseCouponCapacity لا هنا.
     */
    protected function releaseCoupon(ProductInvoice|ServiceInvoice $invoice): void
    {
        ReleaseCouponCapacity::apply($invoice);
    }
}
