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
use App\Enums\InvoiceTypeEnum;
use App\Enums\StockMovementTypeEnum;
use App\Models\ProductInvoice;
use App\Models\Refund;
use App\Models\ServiceInvoice;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records a refund against a product or service invoice. All side effects are
 * applied atomically:
 *  - product refunds may return stock to inventory (return_in movements), and
 *    service refunds may likewise return the materials their services drew out
 *    of it — كلاهما اختياري ومرة واحدة لكل فاتورة;
 *  - service refunds bring the employee's commission down to its share of what
 *    is still collected (task 191) — *unpaid* commission only, by inserting
 *    negative offsetting rows in the immutable commission ledger;
 *  - both types unwind the invoice's loyalty effect by the same refunded
 *    fraction (earned points clawed back, redeemed points returned, cumulative
 *    spend rolled back);
 *  - and when the refund exhausts everything that was collected on the invoice,
 *    the invoice itself is sealed as RETURNED and its coupon capacity released.
 *
 * سقفُ المرتجع هو ما حُصِّل من الفاتورة لا إجماليُّها: لا يُردُّ نقداً مالٌ لم
 * يُقبض. والحالة لا تنقلب إلا عند استنفاد ذلك السقف — المرتجع الجزئي يترك
 * الفاتورة قائمةً محتسبةً في المبيعات، وصفُّ مرتجعه وحده هو ما يُطرح منها في
 * التقارير. لو قلبناها بأوّل مرتجع جزئي لسقطت الفاتورة كلُّها من الإيراد
 * (InvoiceStatusEnum::excludedFromRevenue) ولسقط معها صفُّ مرتجعها من الخصم
 * (DailyReportController::refundsDaily) فيضيع الفرق بينهما.
 */
class CreateRefundAction
{
    use WritesServiceInvoiceLines;

    public function __construct(
        private readonly RecordStockMovementAction $recordStockMovement,
        private readonly ReverseLoyaltyForRefundAction $reverseLoyalty,
        private readonly ConsumeServiceMaterialsAction $consumeMaterials,
        private readonly RecalculateIncentivePlanAction $recalculateIncentive,
        private readonly SyncAgentCommissionAction $syncAgentCommission,
    ) {}

    /**
     * @param  array{source_type: string, invoice_id: int, amount: float|string, reason: string, reverse_stock?: bool, payment_method_id?: int|null, receipts?: array<int, UploadedFile>}  $data
     */
    public function handle(array $data, User $actor): Refund
    {
        $type = InvoiceTypeEnum::from($data['source_type']);
        $amount = round((float) $data['amount'], 2);

        return DB::transaction(function () use ($data, $actor, $type, $amount) {
            /** @var ProductInvoice|ServiceInvoice $invoice */
            $invoice = $type->modelClass()::query()
                ->lockForUpdate()
                ->findOrFail($data['invoice_id']);

            // Branch scoping: non super-admins may only refund their own branch.
            if (! $actor->roleName->isSuperAdmin() && $invoice->branch_id !== $actor->branchId) {
                throw ValidationException::withMessages([
                    'invoice_id' => 'هذه الفاتورة لا تخص فرعك.',
                ]);
            }

            if ($invoice->status === InvoiceStatusEnum::CANCELLED) {
                throw ValidationException::withMessages([
                    'invoice_id' => 'لا يمكن إرجاع فاتورة ملغاة.',
                ]);
            }

            if ($invoice->status === InvoiceStatusEnum::RETURNED) {
                throw ValidationException::withMessages([
                    'invoice_id' => 'الفاتورة مُرتجعة بالفعل.',
                ]);
            }

            $alreadyRefunded = (float) Refund::query()
                ->where('invoice_type', $type->modelClass())
                ->where('invoice_id', $invoice->id)
                ->sum('amount');

            // ما حُصِّل فعلاً هو سقف ما يُردّ — لا إجماليُّ الفاتورة. الفاتورة
            // المسدَّدة عند البيع محصَّلها إجماليُّها، والمدفوعة جزئياً مجموعُ
            // دفعاتها، والآجلة صفر: ردُّ نقدٍ لم يُقبض كان يُنقص المحصَّل في
            // التقرير اليومي بمالٍ لم يدخل الصندوق أصلاً.
            $collected = $invoice->paidAmount();

            if ($collected <= 0) {
                throw ValidationException::withMessages([
                    'invoice_id' => 'لم يُحصَّل من هذه الفاتورة شيء، فلا مبلغ يُردّ. تُسترجع الفاتورة الآجلة من شاشة الفواتير.',
                ]);
            }

            if (round($alreadyRefunded + $amount, 2) > round($collected, 2)) {
                $remaining = round(max($collected - $alreadyRefunded, 0), 2);

                throw ValidationException::withMessages([
                    'amount' => "مبلغ المرتجع يتجاوز ما حُصِّل من الفاتورة ({$remaining} ر.س قابلة للإرجاع).",
                ]);
            }

            // عكسُ المخزون اختياري في النوعين: فاتورةُ المنتجات تعيد بضاعتها،
            // وفاتورةُ الخدمات تعيد خاماتها. والإرجاع كامل لا بالنسبة — المرتجع
            // الجزئي مبلغٌ لا مادة، ونصفُ بنرٍ مطبوع لا يعود نصفَ مترٍ من الفينيل.
            $reverseStock = (bool) ($data['reverse_stock'] ?? false);

            if ($reverseStock) {
                $stockAlreadyReversed = Refund::query()
                    ->where('invoice_type', $type->modelClass())
                    ->where('invoice_id', $invoice->id)
                    ->where('stock_reversed', true)
                    ->exists();

                if ($stockAlreadyReversed) {
                    throw ValidationException::withMessages([
                        'reverse_stock' => 'تم إرجاع مخزون هذه الفاتورة مسبقاً.',
                    ]);
                }
            }

            // تاسك 93: كم من هذا المبلغ ردٌّ لقيمة التوصيل؟ قرارُ المحاسب لكل
            // حالة — السائق قد يكون ذهب وتكبّد الوقود، وقد يكون الطلب لم يُشحن.
            // ما زاد على ما بقي من رسم الشحن غير مردود يُقصّ، فلا يُردّ الشحن
            // مرّتين بمرتجعَين جزئيين.
            $shippingRefunded = $this->resolveShippingRefunded($invoice, $type, $data, $amount);

            $refund = Refund::create([
                'branch_id' => $invoice->branch_id,
                'user_id' => $actor->id,
                'source_type' => $type,
                'invoice_id' => $invoice->id,
                'invoice_type' => $type->modelClass(),
                'amount' => $amount,
                'shipping_refunded' => $shippingRefunded,
                'payment_method_id' => $data['payment_method_id'] ?? null,
                'reason' => $data['reason'],
                'stock_reversed' => $reverseStock,
            ]);

            $refund->addReceipts($data['receipts'] ?? []);

            if ($reverseStock) {
                if ($invoice instanceof ServiceInvoice) {
                    // فاتورةٌ لم تُعتمد لم تُخصم خاماتها أصلاً، وفاتورةٌ سبق أن
                    // أُعيدت خاماتها لا تُعاد مرتين — الدالة تكتشف الحالتين من
                    // حركات الفاتورة نفسها، فلا حارس إضافي هنا.
                    $this->consumeMaterials->restore($invoice, (int) $actor->id);
                } else {
                    $this->reverseStock($invoice, $refund, $actor);
                }
            }

            // تاسك 191: صافي المحصَّل نزل، فتنزل العمولة إلى نسبته — من غير المصروف وحده.
            // تاسك 217: ومندوب فاتورة المنتجات (الخدمات يمرّ به syncCommissionLedger).
            $invoice instanceof ServiceInvoice
                ? $this->syncCommissionLedger($invoice, now())
                : $this->syncAgentCommission->handle($invoice, now());

            // النقاط والإنفاق التراكمي يُفكّان بعد كتابة صفّ المرتجع، لأن الحساب
            // يقوم على مجموع ما استُرجع على الفاتورة شاملاً هذه الدفعة.
            $this->reverseLoyalty->handle($invoice, $amount, $shippingRefunded);

            // استُرجع كل ما حُصِّل: الفاتورة مرتجعة. تسقط من الإيراد ومن العمولة
            // المستحقة (ExcludeReturnedCommission)، ولا مطالبة على العميل
            // بباقيها، وتُردّ سعة كوبونها. المرتجع الجزئي لا يبلغ هذا الحدّ
            // فتبقى حالته كما هي.
            if (round($alreadyRefunded + $amount, 2) >= round($collected, 2)) {
                ReleaseCouponCapacity::apply($invoice);
                $invoice->update(['status' => InvoiceStatusEnum::RETURNED]);
            }

            // تاسك 203: المرتجع يُطرح من محقَّق الحوافز في شهر تسجيله.
            if ($invoice instanceof ServiceInvoice) {
                $this->recalculateIncentive->refreshForInvoice($invoice);
            }

            return $refund;
        });
    }

    /**
     * تاسك 93 — كم من مبلغ هذا المرتجع ردٌّ لقيمة التوصيل.
     *
     * قرارُ المحاسب صريحٌ في الطلب (`refund_shipping`)، ويُكتب على صفّ المرتجع
     * ليُقرأ لاحقاً في الولاء والتقارير — ولا يُستنتج نسبياً من المبلغ، فالاستنتاج
     * يخالف قراره في كل مرّة: إمّا يطرح من إنفاق العميل شحناً لم يُردّ، أو يُبقي
     * فيه شحناً رُدّ.
     *
     * وسقفان يحرسانه: ما بقي من رسم الشحن غير مردود (فلا يُردّ مرّتين بمرتجعَين
     * جزئيين)، ومبلغُ هذا المرتجع نفسه (فالشحن جزءٌ منه لا إضافةٌ عليه).
     *
     * @param  array<string, mixed>  $data
     */
    private function resolveShippingRefunded(
        ProductInvoice|ServiceInvoice $invoice,
        InvoiceTypeEnum $type,
        array $data,
        float $amount,
    ): float {
        if (! ($data['refund_shipping'] ?? false)) {
            return 0.0;
        }

        $fee = $invoice->shippingFee();

        if ($fee <= 0) {
            return 0.0;
        }

        $alreadyReturned = (float) Refund::query()
            ->where('invoice_type', $type->modelClass())
            ->where('invoice_id', $invoice->id)
            ->sum('shipping_refunded');

        return max(0.0, round(min($fee - $alreadyReturned, $amount), 2));
    }

    /**
     * Return each linked product line's quantity to inventory — or, undoing the
     * refund (ReviseRefundAction), draw it out again with SALE_OUT.
     */
    public function reverseStock(
        ProductInvoice $invoice,
        Refund $refund,
        User $actor,
        StockMovementTypeEnum $type = StockMovementTypeEnum::RETURN_IN,
        string $note = 'إرجاع فاتورة',
    ): void {
        $invoice->loadMissing('lines.product');

        foreach ($invoice->lines as $line) {
            if (! $line->product) {
                continue;
            }

            $this->recordStockMovement->handle(
                $line->product,
                $type,
                (float) $line->qty,
                [
                    'unit_cost' => $line->product->cost_price,
                    'reference_id' => $refund->id,
                    'reference_type' => Refund::class,
                    'created_by' => $actor->id,
                    'notes' => "{$note} {$invoice->invoice_number}",
                ],
            );
        }
    }
}
