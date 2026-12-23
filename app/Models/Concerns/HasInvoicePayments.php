<?php

namespace App\Models\Concerns;

use App\Enums\InvoiceStatusEnum;
use App\Models\AgentCommissionEntry;
use App\Models\InvoicePayment;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Validation\ValidationException;

/**
 * Shared payment-schedule handling for the two invoice models: an invoice may
 * be settled by a deposit (عربون) plus later payments instead of one payment
 * at the till.
 *
 * The payment rows are the source of truth for what has actually been
 * collected; `total_amount` stays the agreed price of the invoice. An invoice
 * settled directly at the POS carries no payment rows at all — for it, the
 * collected amount is the whole total.
 */
trait HasInvoicePayments
{
    /** @return MorphMany<InvoicePayment, $this> */
    public function payments(): MorphMany
    {
        return $this->morphMany(InvoicePayment::class, 'invoice');
    }

    /** تاسك 217 — دفتر المندوب على هذه الفاتورة. @return MorphMany<AgentCommissionEntry, $this> */
    public function agentCommissionEntries(): MorphMany
    {
        return $this->morphMany(AgentCommissionEntry::class, 'invoice');
    }

    /** دخل شيءٌ من مستحقّ مندوبها دفعةَ مندوب — فلا يُعاد تسعيرها ولا تُسترجع ولا تُعدَّل. */
    public function hasPaidAgentCommission(): bool
    {
        return $this->agentCommissionEntries()->whereNotNull('agent_payment_id')->exists();
    }

    /**
     * تاسكات 191/217 — التحصيل خطوةً خطوة، تُكتب عليه العمولة (دفتر الموظف ودفتر
     * المندوب): بعد كل دفعة بتاريخها نسبةُ ما حُصِّل حتى الآن من الإجمالي، ثم خطوةٌ
     * أخيرة بتاريخ $at على الصافي — المعتمدة محصَّلها إجماليُّها، والمرتجعات تُطرح.
     * لا تتجاوز نسبةُ خطوةٍ الصافي.
     *
     * @return list<array{0: CarbonInterface, 1: float}> [التاريخ، النسبة بين 0 و1]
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
     * ما حُصِّل فعلاً من الفاتورة. الدفعات المسجَّلة هي المرجع؛ فإن لم تكن هناك
     * دفعات فالفاتورة إما سُدِّدت كاملة عند البيع (الإجمالي) أو لم يُقبض منها شيء.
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
     * تاسك 249 — طريقة الدفع المحفوظة للفاتورة: طريقتها، وإلا طريقة آخر دفعة.
     * الموظف يحفظ فاتورته بلا طريقة ويسجّل العربون بطريقته على الدفعة، فلولا
     * هذا لفتحها المدير فارغةً وطُلب منه اختيارها من جديد.
     */
    public function savedPaymentMethodId(): ?int
    {
        return $this->payment_method_id ?? $this->lastMethodPayment()?->payment_method_id;
    }

    /** إيصال الطريقة المحفوظة: على الفاتورة، أو على الدفعة التي جاءت منها الطريقة. */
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
     * ما يقع عليه الخصم الإضافي: الإجمالي قبله، بلا التوصيل — الشحن خارج كل
     * خصم (تاسك 93). فاتورة المنتجات بلا عمود شحن، فيُقرأ صفراً.
     */
    public function discountBase(): float
    {
        return round((float) $this->total_amount - (float) ($this->shipping_fee ?? 0) + (float) $this->manual_discount, 2);
    }

    /**
     * بعد تعديل فاتورةٍ معتمدة، والإجمالي الجديد محفوظ: التحصيل يتبعه. المسدَّدة
     * عند البيع بلا صفوف دفعات محصَّلُها إجماليُّها من تلقاء نفسه، والمسدَّدة
     * بدفعات تُكتب لها دفعة تسوية بالفرق (موجبة أو سالبة) ولا تُمسّ دفعاتها
     * السابقة. والمدفوعة جزئياً لا ينزل إجماليها تحت ما حُصِّل، فإن ساواه اكتمل
     * سدادها — والمتصل يقرأ الحالة بعدها ليكتب أثر الاعتماد.
     *
     * دفعة التسوية = الإجمالي الجديد − السابق، لا − المحصَّل: المدفوعة قد يبقى
     * عليها رسم توصيلٍ طُلب بعد اعتمادها ولم يُحصَّل، فلا يُكتب محصَّلاً بتعديلٍ.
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
     * تاسك 285 — تعديل فاتورةٍ عليها مرتجعٌ جزئي، بعد settleAfterEdit: المرتجع واقعةٌ
     * لا تُمسّ، فلا ينزل المحصَّل إليه (ذلك مرتجعٌ كامل، وطريقه شاشة المرتجعات) ولا
     * رسمُ التوصيل تحت ما رُدّ منه. ومرتجعٌ أعاد المخزون يُتراجع عنه أولاً: التعديل
     * يصرف الأسطر أو يعيدها بلا علمٍ بأن بضاعتها رجعت. داخل معاملة المتصل.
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
     * مدفوعةٌ وعليها متبقٍّ: رسم توصيلٍ اعتُمد بعد اعتمادها ولم يُحصَّل. تقبل دفعته
     * وتبقى «مدفوعة» — أثر اعتمادها (عمولة، نقاط، خامات) كُتب ولا يُعاد.
     */
    public function owesAfterApproval(): bool
    {
        return $this->status === InvoiceStatusEnum::PAID && $this->remainingAmount() > 0;
    }

    /** المتبقي على العميل — لا ينزل تحت الصفر. */
    public function remainingAmount(): float
    {
        return round(max((float) $this->total_amount - $this->paidAmount(), 0), 2);
    }
}
