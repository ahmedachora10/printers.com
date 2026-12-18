<?php

namespace App\Http\Resources\Product;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Product
 */
class ProductResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'sku' => $this->sku,
            'branchId' => $this->branch_id,
            'name' => $this->name,
            'categoryId' => $this->category_id,
            'categoryName' => $this->category?->name,
            'unitId' => $this->unit_id,
            'unitName' => $this->unit?->name,
            'pricingType' => $this->pricing_type->value,
            'purchaseUnitId' => $this->purchase_unit_id,
            'purchaseUnitName' => $this->purchaseUnit?->name,
            'purchaseUnitFactor' => $this->purchase_unit_factor,
            'costPrice' => (float) $this->cost_price,
            'sellingPrice' => (float) $this->selling_price,
            'priceTiers' => $this->price_tiers ?? [],
            'minStockLevel' => (float) $this->min_stock_level,
            'currentStock' => (float) $this->current_stock,
            // النقل بين الفروع: في الطريق إلى هذا الفرع، خارج رصيده حتى يُستلم.
            'inTransit' => (float) ($this->in_transit ?? 0),
            // تاسك 276: أجزاء الرصيد — حين تحمّلها الشاشة (withStockParts + المحجوز).
            'reserved' => (float) ($this->reserved_qty ?? 0),
            'onOrder' => (float) ($this->on_order ?? 0),
            'damaged' => (float) ($this->damaged ?? 0),
            // تاسك 269: صافي المباع في المدّة — مع فلتر «الأكثر/الأقل مبيعاً» وحده.
            'soldQty' => isset($this->sold_qty) ? (float) $this->sold_qty : null,
            'topConsumer' => $this->top_consumer,
            'productMasterId' => $this->product_master_id,
            'barcode' => $this->barcode,
            'isActive' => $this->is_active,
            // يُباع أيضاً من شاشة الموظف كخدمة (SellProductAsServiceAction).
            'soldAsService' => $this->whenLoaded('branchService', fn () => $this->branchService !== null && $this->branchService->product_sale_stopped_at === null, false),
            // نسبة العمولة السابقة تملأ نافذة إعادة التحويل بعد إيقافه.
            'serviceCommissionPct' => $this->whenLoaded('branchService', fn () => $this->branchService ? (float) $this->branchService->base_commission_pct : null),
            // شاشة المنتجات تدير عمولات المنتج المربوط وإعدادات بيعه (أجوبة العميل — السؤال 4).
            'branchServiceId' => $this->whenLoaded('branchService', fn () => $this->branchService?->id),
            'saleSettings' => $this->whenLoaded('branchService', fn () => $this->branchService ? [
                'maxDiscountPct' => (float) $this->branchService->max_discount_pct,
                'maxSellingPrice' => $this->branchService->max_selling_price !== null ? (float) $this->branchService->max_selling_price : null,
                'minSellingPrice' => $this->branchService->min_selling_price !== null ? (float) $this->branchService->min_selling_price : null,
                'noteExamples' => $this->branchService->note_examples ?? [],
            ] : null),
            'valuation' => round((float) $this->current_stock * (float) $this->cost_price, 2),
        ];
    }
}
