<?php

namespace App\Actions\ProductInvoice;

use App\Actions\Agent\SyncAgentCommissionAction;
use App\Actions\Loyalty\EarnLoyaltyPointsAction;
use App\Actions\Loyalty\RedeemLoyaltyPointsAction;
use App\Actions\Loyalty\ReverseLoyaltyForRefundAction;
use App\Actions\ServiceInvoice\Concerns\ReversesServiceInvoiceAccruals;
use App\Actions\StockMovement\RecordStockMovementAction;
use App\Enums\InvoiceStatusEnum;
use App\Enums\StockMovementTypeEnum;
use App\Models\Product;
use App\Models\ProductInvoice;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Edits an existing product invoice — due or paid — in place, under the same number. The guard (not
 * cancelled, not returned, not in an agent payout) is in ProductInvoicePolicy::update.
 *
 * The current invoice's effect is undone first (redeemed points returned, earned ones taken back,
 * the coupon released), then it is fully repriced with the same computation as creation, then the
 * effect is reapplied. Editing does not change the status.
 *
 *  - Stock: only the difference per product — an increase is a sale issue, a decrease a return — so
 *    an edit that leaves quantities alone writes no movement, and the stock ledger stays
 *    insert-only.
 *  - Collection follows the new total: an invoice paid at the sale without payment rows has its
 *    total as its collected amount automatically, while one settled by payments gets a settlement
 *    payment for the difference (positive or negative) and its earlier payments are untouched.
 */
class UpdateProductInvoiceAction
{
    use ReversesServiceInvoiceAccruals;

    public function __construct(
        private readonly CreateProductInvoiceAction $creator,
        private readonly RecordStockMovementAction $recordStockMovement,
        private readonly RedeemLoyaltyPointsAction $redeemLoyaltyPoints,
        private readonly EarnLoyaltyPointsAction $earnLoyaltyPoints,
        private readonly SyncAgentCommissionAction $syncAgentCommission,
        private readonly ReverseLoyaltyForRefundAction $reverseLoyalty,
    ) {}

    /** @param array<string, mixed> $data */
    public function handle(ProductInvoice $invoice, array $data, User $actor, array $receipts = []): ProductInvoice
    {
        return DB::transaction(function () use ($invoice, $data, $actor, $receipts) {
            $invoice = ProductInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            $heldQty = $invoice->lines()->whereNotNull('product_id')->get()
                ->groupBy('product_id')
                ->map(fn ($lines) => round((float) $lines->sum('qty'), 2))
                ->all();

            $this->restoreRedeemedPoints($invoice);
            $this->clawBackEarnedPoints($invoice);
            $this->releaseCoupon($invoice);
            $invoice->lines()->delete();

            $calc = $this->creator->calculate($data, (int) $invoice->branch_id, (float) $invoice->vat_pct, $invoice, $heldQty);
            $previousTotal = (float) $invoice->total_amount;
            $invoice->update($calc['attributes']);
            $invoice->settleAfterEdit($actor->id, $previousTotal);
            $invoice->assertEditKeepsRefunds();

            $invoice->addReceipts($receipts);

            $this->creator->writeLines($invoice, $calc['lines']);
            $this->moveStockByDifference($invoice, $heldQty, $calc['lines'], $actor);

            if ($calc['coupon']) {
                $calc['coupon']->increment('used_count');
            }

            if ($invoice->status === InvoiceStatusEnum::PAID) {
                $this->redeemLoyaltyPoints->handle($invoice);
            }

            // Task 217: the edited agent's rebate by its difference only, at the collected ratio.
            $this->syncAgentCommission->handle($invoice, now());

            $this->earnLoyaltyPoints->handle($invoice);
            $this->reverseLoyalty->reapply($invoice);

            return $invoice->refresh();
        });
    }

    /**
     * @param  array<int, float>  $heldQty
     * @param  list<array<string, mixed>>  $lines
     */
    private function moveStockByDifference(ProductInvoice $invoice, array $heldQty, array $lines, User $actor): void
    {
        $newQty = collect($lines)->filter(fn ($line) => $line['product'])
            ->groupBy(fn ($line) => $line['product']->id)
            ->map(fn ($group) => round($group->sum('qty'), 2))
            ->all();

        foreach (array_unique([...array_keys($heldQty), ...array_keys($newQty)]) as $productId) {
            $delta = round(($newQty[$productId] ?? 0) - ($heldQty[$productId] ?? 0), 2);

            if ($delta === 0.0) {
                continue;
            }

            $product = Product::withTrashed()->findOrFail($productId);

            $this->recordStockMovement->handle(
                $product,
                $delta > 0 ? StockMovementTypeEnum::SALE_OUT : StockMovementTypeEnum::RETURN_IN,
                abs($delta),
                [
                    'unit_cost' => $product->cost_price,
                    'reference_id' => $invoice->id,
                    'reference_type' => ProductInvoice::class,
                    'created_by' => $actor->id,
                    'notes' => "تعديل الفاتورة {$invoice->invoice_number}",
                ],
            );
        }
    }
}
