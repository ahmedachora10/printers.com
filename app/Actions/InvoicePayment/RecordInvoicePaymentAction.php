<?php

namespace App\Actions\InvoicePayment;

use App\Actions\Agent\SyncAgentCommissionAction;
use App\Actions\Incentive\RecalculateIncentivePlanAction;
use App\Actions\Loyalty\EarnLoyaltyPointsAction;
use App\Actions\Loyalty\RedeemLoyaltyPointsAction;
use App\Actions\ServiceInvoice\ConsumeServiceMaterialsAction;
use App\Actions\ServiceInvoice\MarkServiceInvoicePaidAction;
use App\Enums\InvoiceStatusEnum;
use App\Models\InvoicePayment;
use App\Models\ProductInvoice;
use App\Models\ServiceInvoice;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records a payment on an invoice — a deposit or a later payment — and moves the invoice status by
 * what has been collected so far:
 *
 *  - sum of payments < total  → "partially paid", provided it reaches
 *    ServiceInvoice::paymentFloor() (materials, Task 192), and the collected ratio of the employee
 *    commission is written on the payment date (Task 191)
 *  - sum of payments = total  → "paid", with the last payment's moment as the paid date, then the
 *    usual approval paths run (employee commission in commission_ledger, and loyalty points:
 *    deducting what the customer redeemed and crediting what they earned).
 *
 * No payment is recorded on a paid, cancelled or returned invoice, so an approved invoice is never
 * approved again nor its commission or points written twice. The employee's approval notification
 * is sent by the controller outside the transaction, only when this payment completes the
 * settlement.
 *
 * The payments table is insert-only: a wrong payment is corrected through here with an opposite
 * negative amount, as long as the sum of payments stays between zero and the invoice total.
 */
class RecordInvoicePaymentAction
{
    public function __construct(
        private readonly MarkServiceInvoicePaidAction $markServiceInvoicePaid,
        private readonly EarnLoyaltyPointsAction $earnLoyaltyPoints,
        private readonly RedeemLoyaltyPointsAction $redeemLoyaltyPoints,
        private readonly RecalculateIncentivePlanAction $recalculateIncentive,
        private readonly ApplyInvoiceDiscountAction $applyDiscount,
        private readonly SyncAgentCommissionAction $syncAgentCommission,
        private readonly ConsumeServiceMaterialsAction $consumeMaterials,
    ) {}

    /**
     * @param  array{amount: float|string, discount?: float|string|null, paid_at?: string|null, payment_method_id?: int|null, notes?: string|null}  $data
     * @param  array<int, UploadedFile>  $receipts  The transfer receipt when the payment method requires one
     * @param  bool  $confirmedShortage  The approver's acknowledgement of a materials stock shortage when this payment closes the invoice
     */
    public function handle(ProductInvoice|ServiceInvoice $invoice, array $data, User $actor, array $receipts = [], bool $confirmedShortage = false): InvoicePayment
    {
        return DB::transaction(function () use ($invoice, $data, $actor, $receipts, $confirmedShortage) {
            // Locking the invoice row serializes concurrent payments, so two collections cannot
            // pass together and exceed the total.
            $invoice = $invoice->newQuery()->whereKey($invoice->getKey())->lockForUpdate()->firstOrFail();

            $owesAfterApproval = $invoice->owesAfterApproval();

            if (! $invoice->status->acceptsPayment() && ! $owesAfterApproval) {
                throw ValidationException::withMessages([
                    'amount' => $invoice->status === InvoiceStatusEnum::PAID
                        ? 'الفاتورة مسدَّدة بالكامل — لا يمكن تسجيل دفعة جديدة عليها.'
                        : 'لا يمكن تسجيل دفعة على فاتورة ملغاة أو مرتجعة.',
                ]);
            }

            // A discount accompanying the payment ("80, and the other 20 is a discount") is applied
            // first, so the payment is measured against the new remainder and closes the invoice if
            // it covers it.
            if ((float) ($data['discount'] ?? 0) !== 0.0) {
                $this->applyDiscount->handle($invoice, (float) $data['discount']);
            }

            $amount = round((float) $data['amount'], 2);
            $total = round((float) $invoice->total_amount, 2);
            $collected = round((float) $invoice->payments()->sum('amount'), 2);
            $remaining = round($total - $collected, 2);

            if ($amount === 0.0) {
                throw ValidationException::withMessages(['amount' => 'أدخل مبلغ الدفعة.']);
            }

            if ($amount > $remaining) {
                throw ValidationException::withMessages([
                    'amount' => 'المبلغ يتجاوز المتبقي على الفاتورة. المتبقي: '.number_format($remaining, 2).' ر.س.',
                ]);
            }

            // A negative correcting payment may not bring the collected amount below zero.
            if (round($collected + $amount, 2) < 0) {
                throw ValidationException::withMessages([
                    'amount' => 'لا يمكن أن يقل مجموع الدفعات عن صفر. المحصَّل حالياً: '.number_format($collected, 2).' ر.س.',
                ]);
            }

            // Task 192: a partial payment is refused unless the collected amount then reaches the
            // materials cost. The completing payment is always accepted.
            $partial = $invoice instanceof ServiceInvoice
                && ! $owesAfterApproval
                && $amount > 0
                && round($collected + $amount, 2) < $total;

            if ($partial && $amount < ($min = $invoice->minimumPayment() ?? 0.0)) {
                throw ValidationException::withMessages([
                    'amount' => 'أقلّ مبلغ مقبول للدفعة: '.number_format($min, 2).' ر.س — يغطّي تكلفة الخامات.',
                ]);
            }

            $paidAt = isset($data['paid_at']) && $data['paid_at'] !== null
                ? Date::parse($data['paid_at'])
                : now();

            $payment = $invoice->payments()->create([
                'branch_id' => $invoice->branch_id,
                'payment_method_id' => $data['payment_method_id'] ?? null,
                'amount' => $amount,
                'paid_at' => $paidAt,
                'recorded_by' => $actor->id,
                'notes' => $data['notes'] ?? null,
            ]);

            $payment->addReceipts($receipts);

            // Already approved: the payment is mere collection — but it counts as sales in its
            // month (Task 201).
            if ($owesAfterApproval) {
                if ($invoice instanceof ServiceInvoice) {
                    $this->recalculateIncentive->refreshForInvoice($invoice);
                }

                return $payment;
            }

            if (round($collected + $amount, 2) >= $total) {
                $this->settle($invoice, $paidAt, $confirmedShortage);
            } else {
                $invoice->update(['status' => InvoiceStatusEnum::PARTIALLY_PAID]);

                // Task 191: this payment's share of the commission on its date — and a negative
                // correction reverses it. Task 201: a partial payment enters the achieved amount
                // for its own value in its month.
                if ($invoice instanceof ServiceInvoice) {
                    // A product sold as a service leaves stock with the first payment, and returns
                    // if a negative payment brings the collected amount back to zero — then the
                    // next real payment issues it.
                    if (round($collected + $amount, 2) > 0) {
                        $this->markServiceInvoicePaid->drawProductLines($invoice, $confirmedShortage);
                    } else {
                        $this->consumeMaterials->restore($invoice, (int) $actor->id);
                    }

                    $this->markServiceInvoicePaid->syncCommissionLedger($invoice, $paidAt);
                    $this->recalculateIncentive->refreshForInvoice($invoice);
                } else {
                    // Task 217: a product invoice's agent takes the payment's share on its date.
                    $this->syncAgentCommission->handle($invoice, $paidAt);
                }
            }

            return $payment;
        });
    }

    /**
     * A discount without a payment (the "add discount" button). If the collected amount covers the
     * new total the invoice is closed, with the last payment's moment as its paid date — that is
     * when the money arrived, not when the discount was given.
     */
    public function discount(ProductInvoice|ServiceInvoice $invoice, float $delta, bool $confirmedShortage = false): void
    {
        DB::transaction(function () use ($invoice, $delta, $confirmedShortage) {
            $invoice = $invoice->newQuery()->whereKey($invoice->getKey())->lockForUpdate()->firstOrFail();

            $this->applyDiscount->handle($invoice, $delta);

            $collected = round((float) $invoice->payments()->sum('amount'), 2);

            if ($collected > 0 && $collected >= round((float) $invoice->total_amount, 2)) {
                $this->settle($invoice, Date::parse($invoice->payments()->max('paid_at')), $confirmedShortage);
            }
        });
    }

    /**
     * Fully settled: runs the same approval paths the accountant takes when approving a whole
     * invoice. Service invoices go through MarkServiceInvoicePaidAction (commission + points),
     * while product invoices have no commission, leaving only the points to credit.
     */
    private function settle(ProductInvoice|ServiceInvoice $invoice, CarbonInterface $paidAt, bool $confirmedShortage = false): void
    {
        if ($invoice instanceof ServiceInvoice) {
            $this->markServiceInvoicePaid->handle($invoice, $paidAt, $confirmedShortage);

            return;
        }

        $invoice->update([
            'status' => InvoiceStatusEnum::PAID,
            'paid_at' => $paidAt,
        ]);

        $this->syncAgentCommission->handle($invoice, $paidAt);

        // Deduct the reserved points, then credit the earned ones, in the same order as approving a
        // service invoice.
        $this->redeemLoyaltyPoints->handle($invoice);
        $this->earnLoyaltyPoints->handle($invoice);
    }
}
