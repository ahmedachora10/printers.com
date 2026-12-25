<?php

namespace App\Actions\Coupon;

use App\Models\Coupon;
use App\Models\ProductInvoice;
use App\Models\ServiceInvoice;

/**
 * Give back the coupon capacity used by an invoice whose effect was undone — by cancellation, edit
 * or full refund. One rule called by both refund paths (the employee return through
 * ReversesServiceInvoiceAccruals and the accountant refund through CreateRefundAction), and for
 * both invoice types — a product invoice carries a coupon just as a service invoice does.
 *
 * Written as a static function because its caller is a trait with no dependency injection, in the
 * manner of ExcludeReturnedCommission.
 */
class ReleaseCouponCapacity
{
    /**
     * Give a coupon's capacity back (never below zero). No-op for an invoice
     * that carried no coupon.
     */
    public static function apply(ProductInvoice|ServiceInvoice $invoice): void
    {
        if ($invoice->coupon_id === null) {
            return;
        }

        Coupon::query()
            ->whereKey($invoice->coupon_id)
            ->where('used_count', '>', 0)
            ->decrement('used_count');
    }
}
