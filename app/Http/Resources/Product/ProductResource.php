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
        $seesCosts = (bool) $request->user()?->seesProductCosts();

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
            'costPrice' => $seesCosts ? (float) $this->cost_price : null,
            'sellingPrice' => (float) $this->selling_price,
            'priceTiers' => $this->price_tiers ?? [],
            'minStockLevel' => (float) $this->min_stock_level,
            'currentStock' => (float) $this->current_stock,
            // Transfers between branches: on its way to this branch, outside its balance until
            // received.
            'inTransit' => (float) ($this->in_transit ?? 0),
            // Task 276: the parts of the balance — when the screen loads them (withStockParts +
            // reserved).
            'reserved' => (float) ($this->reserved_qty ?? 0),
            'onOrder' => (float) ($this->on_order ?? 0),
            'damaged' => (float) ($this->damaged ?? 0),
            // Task 269: net sold over the period — with the "best/least selling" filter only.
            'soldQty' => isset($this->sold_qty) ? (float) $this->sold_qty : null,
            'topConsumer' => $this->top_consumer,
            'productMasterId' => $this->product_master_id,
            'barcode' => $this->barcode,
            'isActive' => $this->is_active,
            // Also sold from the employee screen as a service (SellProductAsServiceAction).
            'soldAsService' => $this->whenLoaded('branchService', fn () => $this->isSoldInPos(), false),
            // The previous commission rate fills the dialog when converting again after stopping
            // it.
            'serviceCommissionPct' => $this->whenLoaded('branchService', fn () => $this->branchService ? (float) $this->branchService->base_commission_pct : null),
            // The products screen manages a linked product's commissions and selling settings
            // (client answers — question 4).
            'branchServiceId' => $this->whenLoaded('branchService', fn () => $this->branchService?->id),
            'saleSettings' => $this->whenLoaded('branchService', fn () => $this->branchService ? [
                'maxDiscountPct' => (float) $this->branchService->max_discount_pct,
                'maxSellingPrice' => $this->branchService->max_selling_price !== null ? (float) $this->branchService->max_selling_price : null,
                'minSellingPrice' => $this->branchService->min_selling_price !== null ? (float) $this->branchService->min_selling_price : null,
                'deductMaterials' => $this->branchService->deduct_materials,
                'noteExamples' => $this->branchService->note_examples ?? [],
            ] : null),
            'valuation' => $seesCosts ? round((float) $this->current_stock * (float) $this->cost_price, 2) : null,
        ];
    }
}
