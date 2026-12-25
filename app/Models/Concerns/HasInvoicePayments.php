<?php

namespace App\Models\Concerns;

use App\Enums\InvoiceStatusEnum;
use App\Models\AgentCommissionEntry;
use App\Models\InvoicePayment;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Validation\ValidationException;

/**
 * Shared payment-schedule handling for the two invoice models: an invoice may be settled by a
 * deposit plus later payments instead of one payment at the till.
 *
 * The payment rows are the source of truth for what has actually been collected; `total_amount`
 * stays the agreed price of the invoice. An invoice settled directly at the POS carries no payment
 * rows at all — for it, the collected amount is the whole total.
 */
trait HasInvoicePayments
{
    /** @return MorphMany<InvoicePayment, $this> */
    public function payments(): MorphMany
    {
        return $this->morphMany(InvoicePayment::class, 'invoice');
    }

    /** Task 217 — the agent's ledger on this invoice. @return MorphMany<AgentCommissionEntry, $this> */
    public function agentCommissionEntries(): MorphMany
    {
        return $this->morphMany(AgentCommissionEntry::class, 'invoice');
    }

    /**
     * Some of its agent's due went into an agent payout — so it is not repriced, returned or
     * edited.
     */
    public function hasPaidAgentCommission(): bool
    {
        return $this->agentCommissionEntries()->whereNotNull('agent_payment_id')->exists();
    }

    /**
     * Tasks 191/217 — collection step by step, on which commission is written (the employee's
     * ledger and the agent's): after each payment, at its date, the ratio collected so far to the
     * total, then a final step dated $at on the net — an approved invoice's collected amount is its
     * total, and refunds are subtracted. No step's ratio exceeds the net.
     *
     * @return list<array{0: CarbonInterface, 1: float}> [date, ratio between 0 and 1]
     */
    public function collectionSteps(CarbonInterface $at): array
    {
        $total = round((float) $this->total_amount, 2);
        $payments = $this->payments()->orderBy('paid_at')->orderBy('id')->get(['amount', 'paid_at']);
        $net = round(($this->status === InvoiceStatusEnum::PAID ? $total : (float) $payments->sum('amount'))
            - (float) $this->refunds()->sum('amount'), 2);
        $ratio = fn (float $collected) => $total > 0 ? min(max(min($collected, $net), 0) / $total, 1.0) : 1.0;

        $steps = [];
        $running = 0.0;
        foreach ($payments as $payment) {
            $steps[] = [$payment->paid_at, $ratio($running = round($running + (float) $payment->amount, 2))];
        }
        $steps[] = [$at, $ratio($net)];

        return $steps;
    }

    /**
     * What was actually collected on the invoice. The recorded payments are the reference; if there
     * are none, the invoice was either settled in full at the sale (the total) or nothing was
     * received on it.
     */
    public function paidAmount(): float
    {
        $payments = $this->relationLoaded('payments')
            ? $this->payments
            : $this->payments()->get();

        if ($payments->isEmpty()) {
            return $this->status->isPaid() ? (float) $this->total_amount : 0.0;
        }

        return round((float) $payments->sum('amount'), 2);
    }

    /**
     * Task 249 — the invoice's saved payment method: its own, otherwise the last payment's. The
     * employee saves their invoice without a method and records the deposit with its method on the
     * payment, so without this the manager would open it empty and be asked to choose it again.
     */
    public function savedPaymentMethodId(): ?int
    {
        return $this->payment_method_id ?? $this->lastMethodPayment()?->payment_method_id;
    }

    /** The saved method's receipt: on the invoice, or on the payment the method came from. */
    public function hasSavedReceipt(): bool
    {
        return $this->hasReceipt()
            || ($this->payment_method_id === null && (bool) $this->lastMethodPayment()?->hasReceipt());
    }

    private function lastMethodPayment(): ?InvoicePayment
    {
        return $this->payments()->whereNotNull('payment_method_id')->latest('paid_at')->latest('id')->first();
    }

    /**
     * What the extra discount falls on: the total before it, without delivery — shipping is outside
     * every discount (Task 93). A product invoice has no shipping column, so it reads as zero.
     */
    public function discountBase(): float
    {
        return round((float) $this->total_amount - (float) ($this->shipping_fee ?? 0) + (float) $this->manual_discount, 2);
    }

    /**
     * After editing an approved invoice, with the new total saved: collection follows it. One
     * settled at the sale with no payment rows has its total as its collected amount automatically,
     * while one settled by payments gets an adjustment payment written for the difference (positive
     * or negative) and its earlier payments are untouched. A partially paid one's total does not go
     * below what was collected; if it equals it, its settlement is complete — and the caller reads
     * the status afterwards to write the approval effects.
     *
     * The adjustment payment = the new total − the previous one, not − the collected amount: a paid
     * invoice may still owe a delivery fee requested after its approval and not collected, so an
     * edit must not write it as collected.
     */
    public function settleAfterEdit(int $actorId, float $previousTotal): void
    {
        if (! $this->payments()->exists()) {
            return;
        }

        $total = round((float) $this->total_amount, 2);
        $collected = round((float) $this->payments()->sum('amount'), 2);

        if ($this->status === InvoiceStatusEnum::PARTIALLY_PAID) {
            if ($total < $collected) {
                throw ValidationException::withMessages([
                    'lines' => 'الإجمالي الجديد أقل مما حُصِّل من الفاتورة ('.number_format($collected, 2).' ر.س).',
                ]);
            }

            if ($total === $collected) {
                $this->update(['status' => InvoiceStatusEnum::PAID, 'paid_at' => $this->payments()->max('paid_at')]);
            }
        } elseif ($this->status === InvoiceStatusEnum::PAID && $total !== round($previousTotal, 2)) {
            $this->payments()->create([
                'branch_id' => $this->branch_id,
                'payment_method_id' => $this->payment_method_id,
                'amount' => round($total - $previousTotal, 2),
                'paid_at' => now(),
                'recorded_by' => $actorId,
                'notes' => 'تسوية بعد تعديل الفاتورة',
            ]);
        }
    }

    /**
     * Task 285 — editing an invoice that has a partial refund, after settleAfterEdit: the refund is
     * a fact that is not touched, so neither does the collected amount drop to it (that is a full
     * refund, whose path is the refunds screen) nor the delivery fee below what was refunded of it.
     * A refund that restored stock is undone first: the edit draws or restores the lines without
     * knowing their goods came back. Inside the caller's transaction.
     */
    public function assertEditKeepsRefunds(): void
    {
        $refunds = $this->refunds()->get();

        if ($refunds->isEmpty()) {
            return;
        }

        $refunded = round((float) $refunds->sum('amount'), 2);

        $message = match (true) {
            $refunds->contains('stock_reversed', true) => 'أُعيد مخزون هذه الفاتورة بمرتجع. تراجع عن المرتجع أولاً ثم عدّلها.',
            $this->unsetRelation('payments')->paidAmount() <= $refunded => 'الإجمالي الجديد يجب أن يزيد على ما رُدّ من الفاتورة ('.number_format($refunded, 2).' ر.س).',
            $this->shippingFee() < round((float) $refunds->sum('shipping_refunded'), 2) => 'رسم التوصيل الجديد أقل مما رُدّ منه للعميل.',
            default => null,
        };

        if ($message !== null) {
            throw ValidationException::withMessages(['lines' => $message]);
        }
    }

    /**
     * Paid with a remainder: a delivery fee approved after the invoice's approval and not
     * collected. It accepts that payment and stays "paid" — its approval effects (commission,
     * points, materials) were written and are not repeated.
     */
    public function owesAfterApproval(): bool
    {
        return $this->status === InvoiceStatusEnum::PAID && $this->remainingAmount() > 0;
    }

    /** What the customer still owes — never below zero. */
    public function remainingAmount(): float
    {
        return round(max((float) $this->total_amount - $this->paidAmount(), 0), 2);
    }
}
