<?php

namespace App\Actions\Refund;

use App\Actions\AccountReconciliation\ApproveAccountReconciliationAction;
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
use App\Models\AgentPayment;
use App\Models\CommissionPayment;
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
 * Records a refund against a product or service invoice. All side effects are applied atomically:
 *  - product refunds may return stock to inventory (return_in movements), and service refunds may
 *    likewise return the materials their services drew out of it — both optional and once per
 *    invoice;
 *  - service refunds bring the employee's commission down to its share of what is still collected
 *    (task 191) — *unpaid* commission only, by inserting negative offsetting rows in the immutable
 *    commission ledger;
 *  - both types unwind the invoice's loyalty effect by the same refunded fraction (earned points
 *    clawed back, redeemed points returned, cumulative spend rolled back);
 *  - and when the refund exhausts everything that was collected on the invoice, the invoice itself
 *    is sealed as RETURNED and its coupon capacity released.
 *
 * The refund ceiling is what was collected on the invoice, not its total: money that was never
 * received is not refunded in cash. The status only flips once that ceiling is exhausted — a
 * partial refund leaves the invoice standing and counted in sales, and its refund row alone is what
 * the reports subtract. Flipping it at the first partial refund would drop the whole invoice from
 * revenue (InvoiceStatusEnum::excludedFromRevenue) and drop its refund row from the deduction with
 * it (DailyReportController::refundsDaily), losing the difference between them.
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
        private readonly ApproveAccountReconciliationAction $reconciliations,
    ) {}

    /**
     * @param  array{source_type: string, invoice_id: int, amount: float|string, reason: string, reverse_stock?: bool, payment_method_id?: int|null, refund_date?: string|null, receipts?: array<int, UploadedFile>}  $data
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

            // What was actually collected is the refund ceiling — not the invoice total. An invoice
            // paid at the sale has collected its total, a partially paid one the sum of its
            // payments, and a due one zero: refunding cash that was never received used to reduce
            // the daily report's collections by money that never entered the drawer.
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

            // Reversing stock is optional for both types: a product invoice returns its goods, a
            // service invoice its materials. The return is whole, not proportional — a partial
            // refund is an amount, not material, and half a printed banner does not come back as
            // half a meter of vinyl.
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

            // Task 93: how much of this amount refunds the delivery fee? The accountant decides
            // case by case — the driver may have gone out and burned fuel, or the order may never
            // have shipped. Anything above what is still unrefunded of the shipping fee is clamped,
            // so shipping is not refunded twice through two partial refunds.
            $shippingRefunded = $this->resolveShippingRefunded($invoice, $type, $data, $amount);

            // Task 300: the refund's day is its created_at — every report, commission and incentive
            // already reads it from there. When it was really typed in stays in the activity log.
            $date = filled($data['refund_date'] ?? null) ? Carbon::parse($data['refund_date'])->setTimeFrom(now()) : now();
            $backdated = ! $date->isToday();
            $duesBefore = null;

            if ($backdated) {
                $this->assertDateAllowed($invoice, $date);
                // An ended month's incentive is only recomputed through the revision path.
                $duesBefore = $invoice instanceof ServiceInvoice ? $this->recalculateIncentive->duesInMonth($invoice, $date) : null;
            }

            $refund = (new Refund)->fill([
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
            ])->forceFill(['created_at' => $date]);
            $refund->save();

            $refund->addReceipts($data['receipts'] ?? []);

            if ($reverseStock) {
                if ($invoice instanceof ServiceInvoice) {
                    // An unapproved invoice never had its materials deducted, and one whose
                    // materials were already returned is not returned twice — the function detects
                    // both from the invoice's own movements, so no extra guard here.
                    $this->consumeMaterials->restore($invoice, (int) $actor->id);
                } else {
                    $this->reverseStock($invoice, $refund, $actor);
                }
            }

            // Task 191: net collection went down, so commission drops to its ratio — from the
            // unpaid part only. Task 217: and a product invoice's agent (for services
            // syncCommissionLedger covers it).
            $invoice instanceof ServiceInvoice
                ? $this->syncCommissionLedger($invoice, $date)
                : $this->syncAgentCommission->handle($invoice, $date);

            // Points and cumulative spend are unwound after the refund row is written, because the
            // computation is based on everything refunded on the invoice including this one.
            $this->reverseLoyalty->handle($invoice, $amount, $shippingRefunded);

            // Everything collected was refunded: the invoice is returned. It drops out of revenue
            // and due commission (ExcludeReturnedCommission), the customer owes nothing of its
            // remainder, and its coupon capacity is given back. A partial refund does not get this
            // far, so its status stays as is.
            if (round($alreadyRefunded + $amount, 2) >= round($collected, 2)) {
                ReleaseCouponCapacity::apply($invoice);
                $invoice->update(['status' => InvoiceStatusEnum::RETURNED]);
            }

            // Task 203: the refund is subtracted from the incentive achieved amount in the month it
            // was recorded.
            if ($invoice instanceof ServiceInvoice) {
                $this->recalculateIncentive->refreshForInvoice($invoice, $duesBefore);
            }

            if ($backdated) {
                $this->reconciliations->flagIfChanged((int) $invoice->branch_id, $date->toDateString());
            }

            return $refund;
        });
    }

    /**
     * Task 300 (client answer): a refund is not dated into — or moved out of — a day whose
     * commission was paid out, to the invoice's employees or its agents; nor before the invoice
     * collected anything.
     */
    public function assertDateAllowed(ProductInvoice|ServiceInvoice $invoice, CarbonInterface $date): void
    {
        $collectedAt = $invoice->payments()->min('paid_at') ?? $invoice->paid_at ?? $invoice->created_at;

        if ($date->toDateString() < Carbon::parse($collectedAt)->toDateString()) {
            throw ValidationException::withMessages(['refund_date' => 'تاريخ المرتجع لا يسبق تاريخ تحصيل الفاتورة.']);
        }

        $covering = fn ($query) => $query->whereDate('period_start', '<=', $date)->whereDate('period_end', '>=', $date)->exists();

        $paidOut = ($invoice instanceof ServiceInvoice
                && $covering(CommissionPayment::query()->whereIn('user_id', $invoice->helpers()->pluck('user_id')->push($invoice->user_id))))
            || $covering(AgentPayment::query()->where('branch_id', $invoice->branch_id)
                ->whereIn('agent_id', array_keys($this->syncAgentCommission->owed($invoice))));

        if ($paidOut) {
            throw ValidationException::withMessages(['refund_date' => "صُرفت عمولة يوم {$date->format('d/m/Y')}، فلا يمكن تأريخ المرتجع فيه أو نقله منه."]);
        }
    }

    /**
     * Task 93 — how much of this refund's amount refunds the delivery fee.
     *
     * The accountant's decision is explicit in the request (`refund_shipping`) and written on the
     * refund row to be read later by loyalty and the reports — never inferred proportionally from
     * the amount, since inference contradicts the decision every time: it either subtracts
     * unrefunded shipping from the customer's spend, or leaves refunded shipping in it.
     *
     * Two ceilings guard it: what is still unrefunded of the shipping fee (so it is not refunded
     * twice through two partial refunds), and the amount of this refund itself (shipping is a part
     * of it, not an addition).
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
