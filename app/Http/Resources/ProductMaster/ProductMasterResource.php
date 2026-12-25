<?php

namespace App\Http\Resources\ProductMaster;

use App\Models\Product;
use App\Models\ProductMaster;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * @mixin ProductMaster
 */
class ProductMasterResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'variantOfId' => $this->variant_of_id,
            'name' => $this->name,
            'sku' => $this->sku,
            'barcode' => $this->barcode,
            'categoryId' => $this->category_id,
            'categoryName' => $this->category?->name,
            'unitId' => $this->unit_id,
            'unitName' => $this->unit?->name,
            'pricingType' => $this->pricing_type->value,
            'purchaseUnitId' => $this->purchase_unit_id,
            'purchaseUnitFactor' => $this->purchase_unit_factor,
            'description' => $this->description,
            'color' => $this->color,
            'size' => $this->size,
            'images' => $this->whenLoaded('media', fn () => $this->getMedia('images')
                ->map(fn (Media $m) => ['id' => $m->id, 'url' => $m->getUrl()])->values()),
            // The linked branch rows — a branch manager sees their branch alone (filtered in the
            // controller).
            'branches' => $this->whenLoaded('products', fn () => $this->products->map(fn (Product $p) => [
                'productId' => $p->id,
                'branchId' => $p->branch_id,
                'branchName' => $p->branch?->name,
                'sellingPrice' => (float) $p->selling_price,
                'costPrice' => (float) $p->cost_price,
                // Task 274: the selling price includes VAT (Task 37), so the margin is on its net:
                // (net − cost) ÷ net.
                'netPrice' => $net = round($p->selling_price / (1 + (float) $p->branch?->vat_rate_override / 100), 2),
                'margin' => $net > 0 ? round(($net - $p->cost_price) / $net * 100, 2) : null,
                'minStockLevel' => (float) $p->min_stock_level,
                'currentStock' => (float) $p->current_stock,
                'isActive' => (bool) $p->is_active,
                'priceTiers' => $p->price_tiers,
            ])->values()),
            'variants' => self::collection($this->whenLoaded('variants')),
        ];
    }
}
