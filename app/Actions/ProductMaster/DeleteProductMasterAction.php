<?php

namespace App\Actions\ProductMaster;

use App\Enums\StockMovementTypeEnum;
use App\Models\Product;
use App\Models\ProductMaster;
use App\Models\PurchaseOrderLine;
use App\Models\StockMovement;
use App\Models\StockTransferLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Delete a master card with its variants and branch rows (Task 263, client answers 17/12): only if
 * it was never sold, purchased or transferred — an opening balance and adjustments do not block it
 * (they were added by mistake). Otherwise it is stopped in all branches ({@see deactivate}) to
 * preserve the records.
 */
class DeleteProductMasterAction
{
    public function handle(ProductMaster $master): void
    {
        $masters = $master->variants()->get()->push($master);
        $productIds = Product::withTrashed()->whereIn('product_master_id', $masters->modelKeys())->pluck('id');

        if (StockMovement::query()->whereIn('product_id', $productIds)
            ->whereNotIn('type', [StockMovementTypeEnum::OPENING_STOCK, StockMovementTypeEnum::ADJUSTMENT_IN, StockMovementTypeEnum::ADJUSTMENT_OUT])->exists()
            || DB::table('product_invoice_lines')->whereIn('product_id', $productIds)->exists()
            || DB::table('service_invoice_lines')->join('branch_services', 'branch_services.id', '=', 'service_invoice_lines.branch_service_id')
                ->whereIn('branch_services.product_id', $productIds)->exists()
            || PurchaseOrderLine::query()->whereIn('product_id', $productIds)->exists()
            || StockTransferLine::query()->whereIn('product_master_id', $masters->modelKeys())->exists()) {
            throw ValidationException::withMessages(['productMaster' => 'للمنتج مبيعات أو مشتريات أو نقل — أوقفه في كل الفروع بدل حذفه.']);
        }

        DB::transaction(fn () => $masters->each(function (ProductMaster $m): void {
            // Frees the SKU for a new product: UNIQUE on the card and on (SKU, branch) includes
            // deleted rows, and saving writes it to all branch rows (pushToBranches).
            $m->update(['sku' => "{$m->sku}-DEL{$m->id}"]);
            $m->products->each->delete();
            $m->delete();
        }));
    }

    /**
     * "Stop in all branches": the rows of the card and its variants — with their events, so the
     * product's service stops with them.
     */
    public function deactivate(ProductMaster $master): void
    {
        DB::transaction(fn () => Product::query()
            ->whereIn('product_master_id', $master->variants()->pluck('id')->push($master->id))
            ->get()
            ->each->update(['is_active' => false]));
    }
}
