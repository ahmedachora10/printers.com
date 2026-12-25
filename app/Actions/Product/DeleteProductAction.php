<?php

namespace App\Actions\Product;

use App\Enums\PurchaseOrderStatusEnum;
use App\Enums\StockTransferStatusEnum;
use App\Models\Product;
use App\Models\PurchaseOrderLine;
use App\Models\StockTransfer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Deleting the branch row = unlinking the card from the branch (Task 260): a soft delete that keeps
 * movements and invoices, and relinking restores it ({@see CreateProductAction}).
 */
class DeleteProductAction
{
    public function handle(Product $product): bool
    {
        if ($reason = match (true) {
            Schema::hasTable('product_invoice_lines') && DB::table('product_invoice_lines')->where('product_id', $product->id)->exists() => 'لا يمكن حذف منتج مرتبط بفواتير.',
            (float) $product->current_stock !== 0.0 => 'رصيد المنتج في هذا الفرع ليس صفراً — انقله أو سوِّه أولاً.',
            StockTransfer::query()->whereIn('status', [StockTransferStatusEnum::REQUESTED, StockTransferStatusEnum::IN_TRANSIT])
                ->whereHas('lines', fn ($q) => $q->where('from_product_id', $product->id))->exists() => 'للمنتج نقلٌ مفتوح من هذا الفرع.',
            PurchaseOrderLine::query()->where('product_id', $product->id)
                ->whereHas('purchaseOrder', fn ($q) => $q->whereIn('status', [PurchaseOrderStatusEnum::DRAFT, PurchaseOrderStatusEnum::SENT, PurchaseOrderStatusEnum::PARTIAL]))->exists() => 'للمنتج أمر شراء مفتوح في هذا الفرع.',
            default => null,
        }) {
            throw ValidationException::withMessages(['product' => $reason]);
        }

        return DB::transaction(fn () => $product->delete());
    }
}
