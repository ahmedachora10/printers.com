<?php

namespace App\Actions\Refund;

use App\Actions\Agent\SyncAgentCommissionAction;
use App\Actions\Coupon\ReleaseCouponCapacity;
use App\Actions\Incentive\RecalculateIncentivePlanAction;
use App\Actions\Loyalty\ReverseLoyaltyForRefundAction;
use App\Actions\ServiceInvoice\Concerns\WritesServiceInvoiceLines;
use App\Actions\ServiceInvoice\ConsumeServiceMaterialsAction;
use App\Actions\StockMovement\RecordStockMovementAction;
use App\Enums\InvoiceStatusEnum;
use App\Enums\LoyaltyTransactionTypeEnum;
use App\Enums\StockMovementTypeEnum;
use App\Models\Coupon;
use App\Models\LoyaltyTransaction;
use App\Models\ProductInvoice;
use App\Models\Refund;
use App\Models\ServiceInvoice;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * عاجل (16/12/2026) — مدير النظام ومدير الفرع يصحّحان مرتجعاً مسجَّلاً: يعدّلان
 * طريقة ردّه ومبلغه (زيادةً أو نقصاً، في حدود ما حُصِّل)، أو يتراجعان عنه كلّه
 * فتعود الفاتورة إلى حالتها السابقة.
 *
 * التصحيح لا يُنشئ منطقاً موازياً لـ CreateRefundAction؛ يغيّر صفّ المرتجع ثم يعيد
 * مزامنة ما يُشتقّ منه بالأدوات نفسها:
 *  - العمولة (ومستحقّ المندوب): syncCommissionLedger متساوية القوى، تنزل وتصعد؛
 *  - النقاط والإنفاق: ReverseLoyaltyForRefundAction بفرق المبلغ موجباً أو سالباً؛
 *  - الحالة: مرتجعة متى استنفد المرتجعُ المحصَّل، وإلا حالتها قبل الإرجاع — ومعها
 *    سعة الكوبون؛
 *  - الحوافز: refreshForInvoice؛
 *  - التقارير: تُقرأ من جدول المرتجعات (المحذوف ناعماً خارجها) فتتبع وحدها.
 *
 * والمخزون لا يتبع المبلغ (المرتجع الجزئي مالٌ لا مادة)، فيُمسّ في التراجع وحده:
 * ما أعاده المرتجع يُصرف من جديد.
 *
 * يُكتب كل تصحيح صفّاً واحداً في سجلّ النشاط على الفاتورة: الفاعل والوقت والسبب،
 * والمبلغ والطريقة والحالة قبل وبعد.
 */
class ReviseRefundAction
{
    use WritesServiceInvoiceLines;

    public const UPDATED = 'refund updated';

    public const UNDONE = 'refund undone';

    public function __construct(
        private readonly ReverseLoyaltyForRefundAction $reverseLoyalty,
        private readonly ConsumeServiceMaterialsAction $consumeMaterials,
        private readonly RecordStockMovementAction $recordStockMovement,
        private readonly RecalculateIncentivePlanAction $recalculateIncentive,
        private readonly SyncAgentCommissionAction $syncAgentCommission,
    ) {}

    /**
     * @param  array{amount: float|string, payment_method_id: int|string, reason: string, receipts?: array<int, UploadedFile>}  $data
     */
    public function update(Refund $refund, array $data, User $actor): void
    {
        $this->revise($refund, round((float) $data['amount'], 2), (int) $data['payment_method_id'], $data['reason'], $actor, $data['receipts'] ?? []);
    }

    public function undo(Refund $refund, string $reason, User $actor): void
    {
        $this->revise($refund, null, null, $reason, $actor);
    }

    /**
     * @param  float|null  $amount  null = تراجعٌ عن المرتجع كلّه
     * @param  array<int, UploadedFile>  $receipts
     */
    private function revise(Refund $refund, ?float $amount, ?int $methodId, string $reason, User $actor, array $receipts = []): void
    {
        DB::transaction(function () use ($refund, $amount, $methodId, $reason, $actor, $receipts) {
            /** @var ProductInvoice|ServiceInvoice $invoice */
            $invoice = $refund->invoice_type::query()->lockForUpdate()->findOrFail($refund->invoice_id);
            $refund = Refund::query()->lockForUpdate()->findOrFail($refund->id);

            $oldStatus = $invoice->status;
            $wasReturned = $oldStatus === InvoiceStatusEnum::RETURNED;
            $hasPayments = $invoice->payments()->exists();
            // المسدَّدة تحمل paid_at دائماً؛ وبلا دفعات لم يكن لها مرتجعٌ إلا وهي مسدَّدة.
            $prior = $invoice->paid_at !== null || ! $hasPayments ? InvoiceStatusEnum::PAID : InvoiceStatusEnum::PARTIALLY_PAID;
            // paidAmount() يقرأ الحالة: المرتجعة المسدَّدة عند البيع (بلا دفعات) تعطي صفراً.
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

            // صفٌّ واحد في السجلّ يكتبه هذا الإجراء بسببه؛ تسجيل النموذج التلقائي يكرّره بلا سبب.
            $refund->disableLogging();

            if ($amount === null) {
                $refund->delete();

                if ($refund->stock_reversed) {
                    $this->redrawStock($invoice, $refund, $prior, $actor);
                }
            } else {
                $refund->update(['amount' => $amount, 'payment_method_id' => $methodId, 'shipping_refunded' => $newShipping]);
                $refund->addReceipts($receipts);
            }

            $delta = round(($amount ?? 0.0) - $old['amount'], 2);

            if ($delta != 0) {
                // الحالة أولاً: خطوات التحصيل التي تُكتب عليها العمولة تقرأها.
                $this->syncStatus($invoice, $wasReturned, $prior, round($others + ($amount ?? 0.0), 2) >= $collected);

                $invoice instanceof ServiceInvoice
                    ? $this->syncCommissionLedger($invoice, now())
                    : $this->syncAgentCommission->handle($invoice, now());

                $this->reverseLoyalty->handle($invoice, $delta, round($newShipping - $oldShipping, 2));

                if ($invoice instanceof ServiceInvoice) {
                    $this->recalculateIncentive->refreshForInvoice($invoice);
                }
            }

            activity('refunds')
                ->causedBy($actor)
                ->performedOn($invoice)
                ->withProperties([
                    'old' => [...$old, 'status' => $oldStatus->value],
                    'attributes' => [
                        'amount' => $amount,
                        'payment_method_id' => $amount === null ? null : $methodId,
                        'status' => $invoice->status->value,
                    ],
                    'notice_number' => $refund->notice_number,
                    'reason' => $reason,
                ])
                ->log($amount === null ? self::UNDONE : self::UPDATED);
        });
    }

    /**
     * مرتجعة متى استنفدت المرتجعاتُ المحصَّل — وإلا تعود إلى حالتها قبل الإرجاع
     * ويُستعاد ما حرّره الإرجاع: سعة الكوبون، وختم خصم النقاط المستبدلة.
     */
    private function syncStatus(ProductInvoice|ServiceInvoice $invoice, bool $wasReturned, InvoiceStatusEnum $prior, bool $exhausted): void
    {
        // سجلّ الفاتورة كان سيقرأ «مرتجع ⇐ مدفوعة» اعتماداً؛ الانتقال في صفّ هذا الإجراء.
        $invoice->disableLogging();

        if ($exhausted && ! $wasReturned) {
            ReleaseCouponCapacity::apply($invoice);
            $invoice->update(['status' => InvoiceStatusEnum::RETURNED]);
        } elseif (! $exhausted && $wasReturned) {
            if ($invoice->coupon_id !== null) {
                Coupon::query()->whereKey($invoice->coupon_id)->increment('used_count');
            }

            // مسار الاسترجاع يرفع الختم حين يردّ النقاط المستبدلة، والتراجع يعيد
            // خصمها (ReverseLoyaltyForRefundAction) — فيعود الختم معه، وإلا ردّها
            // تعديلٌ أو إرجاعٌ لاحق مرّة ثانية.
            $redeemed = $invoice->points_redeemed_at === null && $invoice->points_redeemed > 0
                && LoyaltyTransaction::query()->where('invoice_type', $invoice->getMorphClass())->where('invoice_id', $invoice->id)
                    ->where('type', LoyaltyTransactionTypeEnum::Redeem)->exists();

            $invoice->update([
                'status' => $prior,
                ...($invoice instanceof ServiceInvoice ? ['return_reason' => null] : []),
                ...($redeemed ? ['points_redeemed_at' => now()] : []),
            ]);
        }

        $invoice->enableLogging();
    }

    /**
     * التراجع عن مرتجعٍ أعاد المخزون: ما أعاده يُصرف ثانية. خامات فاتورة الخدمة
     * تُصرف كما يصرفها الاعتماد (والمدفوعة جزئياً سطورُ منتجاتها وحدها)، وبضاعة
     * فاتورة المنتجات حركةَ صرفٍ مقابل كل حركة إرجاع، مرجعها المرتجع نفسه.
     */
    private function redrawStock(ProductInvoice|ServiceInvoice $invoice, Refund $refund, InvoiceStatusEnum $prior, User $actor): void
    {
        if ($invoice instanceof ServiceInvoice) {
            $this->consumeMaterials->consume($invoice, (int) $actor->id, productLinesOnly: $prior !== InvoiceStatusEnum::PAID);

            return;
        }

        $invoice->loadMissing('lines.product');

        foreach ($invoice->lines as $line) {
            if ($line->product === null) {
                continue;
            }

            $this->recordStockMovement->handle($line->product, StockMovementTypeEnum::SALE_OUT, (float) $line->qty, [
                'unit_cost' => $line->product->cost_price,
                'reference_id' => $refund->id,
                'reference_type' => Refund::class,
                'created_by' => $actor->id,
                'notes' => "تراجع عن مرتجع الفاتورة {$invoice->invoice_number}",
            ]);
        }
    }
}
