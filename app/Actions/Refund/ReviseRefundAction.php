<?php

namespace App\Actions\Refund;

use App\Actions\AccountReconciliation\ApproveAccountReconciliationAction;
use App\Actions\Agent\SyncAgentCommissionAction;
use App\Actions\Coupon\ReleaseCouponCapacity;
use App\Actions\Incentive\RecalculateIncentivePlanAction;
use App\Actions\Loyalty\ReverseLoyaltyForRefundAction;
use App\Actions\ServiceInvoice\Concerns\WritesServiceInvoiceLines;
use App\Actions\ServiceInvoice\ConsumeServiceMaterialsAction;
use App\Enums\InvoiceStatusEnum;
use App\Enums\StockMovementTypeEnum;
use App\Models\Coupon;
use App\Models\ProductInvoice;
use App\Models\Refund;
use App\Models\ServiceInvoice;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Urgent (16/12/2026) — super admins and branch managers correct a recorded refund: they change its
 * method and amount (up or down, within what was collected), or undo it entirely so the invoice
 * goes back to its previous status.
 *
 * The correction builds no logic parallel to CreateRefundAction; it changes the refund row, then
 * resyncs what derives from it with the same tools:
 *  - commission (and the agent's due): syncCommissionLedger is idempotent, going down and up — on
 *    the refund's date, not the correction's, like sales (Task 283);
 *  - points and spend: ReverseLoyaltyForRefundAction with the difference, positive or negative;
 *  - status: returned once refunds exhaust the collected amount, otherwise its status before the
 *    return — along with the coupon capacity;
 *  - incentives: the plan of the refund's month is recomputed even if closed or paid
 *    (RecalculateIncentivePlanAction);
 *  - that day's account reconciliation, if approved: flagged for review;
 *  - reports: read from the refunds table (soft-deleted ones excluded), so they follow on their
 *    own.
 *
 * Stock does not follow the amount (a partial refund is money, not material), so it is only touched
 * when undoing: what the refund returned is issued again.
 *
 * Each correction is written as one activity log row on the invoice: the actor, time and reason,
 * and the amount, method and status before and after.
 */
class ReviseRefundAction
{
    use WritesServiceInvoiceLines;

    public function __construct(
        private readonly ReverseLoyaltyForRefundAction $reverseLoyalty,
        private readonly ConsumeServiceMaterialsAction $consumeMaterials,
        private readonly CreateRefundAction $createRefund,
        private readonly RecalculateIncentivePlanAction $recalculateIncentive,
        private readonly SyncAgentCommissionAction $syncAgentCommission,
        private readonly ApproveAccountReconciliationAction $reconciliations,
    ) {}

    /**
     * @param  array{amount: float|string, payment_method_id: int|string, refund_date?: string|null, receipts?: array<int, UploadedFile>}|null  $data  null = undo the whole refund
     */
    public function handle(Refund $refund, ?array $data, string $reason, User $actor): void
    {
        $amount = $data === null ? null : round((float) $data['amount'], 2);
        $methodId = $data === null ? null : (int) $data['payment_method_id'];

        DB::transaction(function () use ($refund, $amount, $methodId, $data, $reason, $actor) {
            /** @var ProductInvoice|ServiceInvoice $invoice */
            $invoice = $refund->invoice_type::query()->lockForUpdate()->findOrFail($refund->invoice_id);
            $refund = Refund::query()->lockForUpdate()->findOrFail($refund->id);

            $oldStatus = $invoice->status;
            $wasReturned = $oldStatus === InvoiceStatusEnum::RETURNED;
            $hasPayments = $invoice->payments()->exists();
            // A paid invoice always carries paid_at; and one without payments could only have been
            // refunded while paid.
            $prior = $invoice->paid_at !== null || ! $hasPayments ? InvoiceStatusEnum::PAID : InvoiceStatusEnum::PARTIALLY_PAID;
            // paidAmount() reads the status: a returned invoice that was paid at the sale (no
            // payments) yields zero.
            $collected = round($wasReturned && ! $hasPayments ? (float) $invoice->total_amount : $invoice->paidAmount(), 2);
            $others = round((float) $invoice->refunds()->whereKeyNot($refund->id)->sum('amount'), 2);

            if ($amount !== null && round($others + $amount, 2) > $collected) {
                throw ValidationException::withMessages([
                    'amount' => 'المبلغ يتجاوز ما حُصِّل من الفاتورة. الحدّ الأقصى لهذا المرتجع: '.number_format(max($collected - $others, 0), 2).' ر.س.',
                ]);
            }

            $old = ['amount' => (float) $refund->amount, 'payment_method_id' => $refund->payment_method_id];
            $oldShipping = (float) $refund->shipping_refunded;
            $newShipping = $amount === null ? 0.0 : min($oldShipping, $amount);

            // The state before the revision, to isolate its own effect on commission and bonuses
            // already paid (Task 283).
            $ratioBefore = array_slice($invoice->collectionSteps(now()), -1)[0][1];
            $duesBefore = $invoice instanceof ServiceInvoice ? $this->recalculateIncentive->duesInMonth($invoice, $refund->created_at) : [];

            // Task 300: a new day for the refund.
            $oldDate = $refund->created_at;
            $newDate = filled($data['refund_date'] ?? null) ? Carbon::parse($data['refund_date'])->setTimeFrom($oldDate) : $oldDate;
            $moved = ! $newDate->isSameDay($oldDate);

            if ($moved) {
                $this->createRefund->assertDateAllowed($invoice, $oldDate);
                $this->createRefund->assertDateAllowed($invoice, $newDate);
                $duesBefore += $invoice instanceof ServiceInvoice ? $this->recalculateIncentive->duesInMonth($invoice, $newDate) : [];
            }

            // This action writes a single log row with its reason; the model's automatic logging
            // would duplicate it without one.
            $refund->disableLogging();

            // Before the amount changes, so the rest of the revision runs on the new day.
            if ($moved) {
                $this->moveDate($refund, $invoice, $newDate, $prior, $ratioBefore);
            }

            if ($amount === null) {
                $refund->delete();

                if ($refund->stock_reversed) {
                    $this->redrawStock($invoice, $refund, $prior, $actor);
                }
            } else {
                $refund->update(['amount' => $amount, 'payment_method_id' => $methodId, 'shipping_refunded' => $newShipping]);
                $refund->addReceipts($data['receipts'] ?? []);
            }

            $delta = round(($amount ?? 0.0) - $old['amount'], 2);

            if ($delta != 0) {
                // Status first: the collection steps the commission is written on read it.
                $this->syncStatus($invoice, $wasReturned, $prior, round($others + ($amount ?? 0.0), 2) >= $collected);

                $invoice instanceof ServiceInvoice
                    ? $this->syncCommissionLedger($invoice, $refund->created_at, $ratioBefore)
                    : $this->syncAgentCommission->handle($invoice, $refund->created_at, $ratioBefore);

                $this->reverseLoyalty->handle($invoice, $delta, round($newShipping - $oldShipping, 2));
            }

            if (($delta != 0 || $moved) && $invoice instanceof ServiceInvoice) {
                $this->recalculateIncentive->refreshForInvoice($invoice, $duesBefore);
            }

            // Outside the difference condition: changing the method alone moves the amount between
            // network and the rest.
            foreach (array_unique([$oldDate->toDateString(), $newDate->toDateString()]) as $day) {
                $this->reconciliations->flagIfChanged((int) $invoice->branch_id, $day);
            }

            activity('refunds')
                ->causedBy($actor)
                ->performedOn($invoice)
                ->withProperties([
                    'old' => [...$old, 'status' => $oldStatus->value, ...($moved ? ['date' => $oldDate->toDateString()] : [])],
                    'attributes' => [
                        'amount' => $amount,
                        'payment_method_id' => $amount === null ? null : $methodId,
                        'status' => $invoice->status->value,
                        ...($moved ? ['date' => $newDate->toDateString()] : []),
                    ],
                    'notice_number' => $refund->notice_number,
                    'reason' => $reason,
                ])
                ->log($amount === null ? 'refund undone' : 'refund updated');
        });
    }

    /**
     * Task 300 — the commission the refund took goes back on its old day, then is taken again on
     * the new one. The ledger is insert-only, so for the first step the refund counts as zero and
     * the invoice as it was before it; the status is only changed in memory, for collectionSteps.
     */
    private function moveDate(Refund $refund, ProductInvoice|ServiceInvoice $invoice, CarbonInterface $to, InvoiceStatusEnum $prior, float $ratio): void
    {
        $sync = fn (CarbonInterface $at) => $invoice instanceof ServiceInvoice
            ? $this->syncCommissionLedger($invoice, $at, $ratio)
            : $this->syncAgentCommission->handle($invoice, $at, $ratio);

        $amount = $refund->amount;
        $status = $invoice->status;

        $refund->update(['amount' => 0]);
        $invoice->status = $status === InvoiceStatusEnum::RETURNED ? $prior : $status;
        $sync($refund->created_at);

        $refund->forceFill(['amount' => $amount, 'created_at' => $to])->save();
        $invoice->status = $status;
        $sync($to);
    }

    /**
     * Returned once refunds exhaust the collected amount — otherwise it goes back to its status
     * before the return, and what the return released is restored: the coupon capacity and the
     * redeemed points stamp.
     */
    private function syncStatus(ProductInvoice|ServiceInvoice $invoice, bool $wasReturned, InvoiceStatusEnum $prior, bool $exhausted): void
    {
        // The invoice log would have read "returned ⇒ paid" as an approval; the transition is in
        // this action's row.
        $invoice->disableLogging();

        if ($exhausted && ! $wasReturned) {
            ReleaseCouponCapacity::apply($invoice);
            $invoice->update(['status' => InvoiceStatusEnum::RETURNED]);
        } elseif (! $exhausted && $wasReturned) {
            if ($invoice->coupon_id !== null) {
                Coupon::query()->whereKey($invoice->coupon_id)->increment('used_count');
            }

            // The return path lifts the stamp when it gives back redeemed points, and undoing
            // deducts them again (ReverseLoyaltyForRefundAction) — so the stamp returns with it, or
            // a later edit or return would give them back a second time. Points are only deducted
            // on approval, so a partially paid invoice had nothing stamped.
            $redeemed = $prior === InvoiceStatusEnum::PAID && $invoice->points_redeemed_at === null && $invoice->points_redeemed > 0;

            $invoice->update([
                'status' => $prior,
                ...($invoice instanceof ServiceInvoice ? ['return_reason' => null] : []),
                ...($redeemed ? ['points_redeemed_at' => now()] : []),
            ]);
        }

        $invoice->enableLogging();
    }

    /**
     * Undoing a refund that returned stock: what it returned is issued again. A service invoice's
     * materials are issued as approval issues them (a partially paid one its product lines only),
     * and a product invoice's goods as one issue movement per return movement, referencing the
     * refund itself.
     */
    private function redrawStock(ProductInvoice|ServiceInvoice $invoice, Refund $refund, InvoiceStatusEnum $prior, User $actor): void
    {
        if ($invoice instanceof ServiceInvoice) {
            $this->consumeMaterials->consume($invoice, (int) $actor->id, productLinesOnly: $prior !== InvoiceStatusEnum::PAID);

            return;
        }

        $this->createRefund->reverseStock($invoice, $refund, $actor, StockMovementTypeEnum::SALE_OUT, 'تراجع عن مرتجع الفاتورة');
    }
}
