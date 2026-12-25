<?php

namespace App\Actions\Loyalty;

use App\Enums\LoyaltyTransactionTypeEnum;
use App\Models\CustomerBranch;
use App\Models\LoyaltyConfig;
use App\Models\LoyaltyTransaction;
use App\Models\ProductInvoice;
use App\Models\Refund;
use App\Models\ServiceInvoice;
use Illuminate\Database\Eloquent\Builder;

/**
 * Undoes the loyalty effect of an invoice that was refunded partly or fully, in proportion to what
 * was refunded of its total — the same way commission is reversed in CreateRefundAction:
 *
 *  - earned points are taken off the balance, which never drops below zero;
 *  - points the customer redeemed on the invoice are given back, since the refunded amount is cash
 *    and does not include what they paid in points;
 *  - the refunded amount is subtracted from cumulative spend, and the tier never goes down
 *    (business rule: tiers are promoted and only demoted by manual intervention).
 *
 * The computation is based on everything refunded on the invoice so far — not on the single refund
 * — then subtracts what was already applied. So two partial refunds reach exactly what one full
 * refund does, and nothing is taken twice. The same holds for a refund on an invoice already
 * returned through ReversesServiceInvoiceAccruals: what the return path gave back counts here as
 * "already applied".
 *
 * The ledger is immutable: every reversal is a new "manual adjustment" row.
 *
 * Revising a refund downwards or undoing it (ReviseRefundAction) goes through the same computation
 * with a negative amount, so it gives instead of taking: returns the points taken in excess, takes
 * back those returned in excess, and restores spend. Its rows are of the "refund reversal" type
 * because "manual adjustment" is sorted by its sign.
 */
class ReverseLoyaltyForRefundAction
{
    /**
     * @param  float  $refundAmount  The amount of this refund, after its row was written —
     *                               negative when a refund is reduced or undone
     * @param  float  $shippingRefunded  The part of that amount refunding the delivery fee
     *                                   by the accountant's decision (Task 93) — a part of
     *                                   the amount, not an addition to it
     */
    public function handle(ProductInvoice|ServiceInvoice $invoice, float $refundAmount, float $shippingRefunded = 0.0): void
    {
        $invoiceTotal = (float) $invoice->total_amount;

        if ($invoice->customer_id === null || $invoiceTotal <= 0) {
            return;
        }

        // This refund's row is already written, so the sum includes it.
        $refundedToDate = (float) Refund::query()
            ->where('invoice_type', $invoice->getMorphClass())
            ->where('invoice_id', $invoice->id)
            ->sum('amount');

        $fraction = min(1.0, $refundedToDate / $invoiceTotal);

        $earned = $this->pointsOfType($invoice, LoyaltyTransactionTypeEnum::Earn);
        $redeemed = -$this->pointsOfType($invoice, LoyaltyTransactionTypeEnum::Redeem);
        [$alreadyClawed, $alreadyRestored] = $this->adjustmentsSoFar($invoice);

        // Editing an approved invoice reverses its rows entirely and writes them again, so the
        // ratio applies to the standing ones only, and everything before them is reversed. Without
        // an edit, the standing ones are the total.
        $standingEarn = $this->standingEarn($invoice);
        $standingRedeem = $invoice->points_redeemed_at !== null ? min($redeemed, (int) $invoice->points_redeemed) : 0;

        // A new refund only takes and a reduction only gives — so neither flips a rounding
        // difference left by another path (an invoice edit, a balance too small to take from).
        $settle = fn (int $gap) => $refundAmount < 0 ? min(0, $gap) : max(0, $gap);
        $toClaw = $settle($earned - $standingEarn + (int) floor($standingEarn * $fraction) - $alreadyClawed);
        $toRestore = $settle($redeemed - $standingRedeem + (int) floor($standingRedeem * $fraction) - $alreadyRestored);

        // Cumulative spend is only raised in the same block that writes the earning row, so an
        // earning on the invoice is precisely the condition for subtracting from it. The refunded
        // amount is a VAT-inclusive total, the measure spend was added with, so it is subtracted as
        // is without taking VAT out of it.
        //
        // Task 93: except for the part refunding the delivery fee — shipping never entered spend,
        // so it does not leave it. The share is read from the accountant's decision on the refund
        // row, not inferred proportionally: inference would contradict that decision every time.
        $spendRollback = $standingEarn > 0
            ? round($refundAmount - $shippingRefunded, 2)
            : 0.0;

        if ($toClaw === 0 && $toRestore === 0 && $spendRollback == 0) {
            return;
        }

        // The customer's account in the invoice's branch: that is where the points were earned and
        // where they are taken back.
        $account = CustomerBranch::lockFor($invoice->customer_id, (int) $invoice->branch_id);

        if (! $account) {
            return;
        }

        // Take back first, then restore, so balance_after runs in sequence across the two rows.
        // Taking back is capped by the available balance: spent points are not recovered by making
        // the balance negative.
        $removed = min($toClaw, (int) $account->points_balance);

        if ($removed > 0) {
            $account->points_balance -= $removed;
            $this->record($invoice, $account, -$removed, "سحب نقاط مكتسبة بعد مرتجع الفاتورة {$invoice->invoice_number}");
        } elseif ($toClaw < 0) {
            $account->points_balance -= $toClaw;
            $this->record($invoice, $account, -$toClaw, "إعادة نقاط مسحوبة بعد تعديل مرتجع الفاتورة {$invoice->invoice_number}", LoyaltyTransactionTypeEnum::RefundReversal);
        }

        if ($toRestore > 0) {
            $account->points_balance += $toRestore;
            $this->record($invoice, $account, $toRestore, "استرجاع نقاط مستبدلة بعد مرتجع الفاتورة {$invoice->invoice_number}");
        } elseif ($toRestore < 0 && ($retaken = min(-$toRestore, (int) $account->points_balance)) > 0) {
            // Like taking back: the balance does not drop below zero over points spent after they
            // were returned.
            $account->points_balance -= $retaken;
            $this->record($invoice, $account, -$retaken, "إعادة خصم نقاط مستبدلة بعد تعديل مرتجع الفاتورة {$invoice->invoice_number}", LoyaltyTransactionTypeEnum::RefundReversal);
        }

        // The tier follows spend down as it does up, so a refund that brings spend below the tier
        // threshold demotes the customer.
        $newSpend = max(0, (float) $account->cumulative_spend - $spendRollback);

        $account->update([
            'cumulative_spend' => $newSpend,
            'tier' => LoyaltyConfig::forBranch($account->branch_id)->tierForSpend($newSpend),
        ]);
    }

    /**
     * Task 285 — after editing an invoice with a partial refund: its points and spend were written
     * again in full, so the effect of all its refunds is reapplied.
     */
    public function reapply(ProductInvoice|ServiceInvoice $invoice): void
    {
        $refunded = round((float) $invoice->refunds()->sum('amount'), 2);

        if ($refunded > 0) {
            $this->handle($invoice, $refunded, round((float) $invoice->refunds()->sum('shipping_refunded'), 2));
        }
    }

    /**
     * The points standing on the invoice now: the last earning of its current customer. Zero if the
     * edit replaced its customer or added an agent — the earlier earning was reversed and no other
     * written.
     *
     * ponytail: an edit while the loyalty program is paused writes no earning either and is not
     * told apart here; it needs a row sealing the edit cycle if it ever happens.
     */
    private function standingEarn(ProductInvoice|ServiceInvoice $invoice): int
    {
        return EarnLoyaltyPointsAction::hasAgent($invoice) ? 0 : (int) $this->transactions($invoice)
            ->where('type', LoyaltyTransactionTypeEnum::Earn)
            ->where('customer_id', $invoice->customer_id)
            ->latest('id')
            ->value('points');
    }

    private function pointsOfType(ProductInvoice|ServiceInvoice $invoice, LoyaltyTransactionTypeEnum $type): int
    {
        return (int) $this->transactions($invoice)->where('type', $type)->sum('points');
    }

    /**
     * What was already reversed on this invoice, sorted by sign: negative takes back earned points,
     * positive returns redeemed ones — and "refund reversal" rows work the other way round,
     * reducing both.
     *
     * @return array{0: int, 1: int} [clawedBack, restored]
     */
    private function adjustmentsSoFar(ProductInvoice|ServiceInvoice $invoice): array
    {
        $sum = fn (LoyaltyTransactionTypeEnum $type, string $sign) => (int) $this->transactions($invoice)
            ->where('type', $type)->where('points', $sign, 0)->sum('points');
        $adjust = LoyaltyTransactionTypeEnum::ManualAdjust;
        $reversal = LoyaltyTransactionTypeEnum::RefundReversal;

        return [
            -$sum($adjust, '<') - $sum($reversal, '>'),
            $sum($adjust, '>') + $sum($reversal, '<'),
        ];
    }

    /** @return Builder<LoyaltyTransaction> */
    private function transactions(ProductInvoice|ServiceInvoice $invoice): Builder
    {
        return LoyaltyTransaction::query()
            ->where('invoice_id', $invoice->id)
            ->where('invoice_type', $invoice->getMorphClass());
    }

    private function record(
        ProductInvoice|ServiceInvoice $invoice,
        CustomerBranch $account,
        int $points,
        string $notes,
        LoyaltyTransactionTypeEnum $type = LoyaltyTransactionTypeEnum::ManualAdjust,
    ): void {
        $account->record([
            'invoice_id' => $invoice->id,
            'invoice_type' => $invoice->getMorphClass(),
            'type' => $type,
            'points' => $points,
            'notes' => $notes,
        ]);
    }
}
