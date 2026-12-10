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
            // صفوف الفروع المربوطة — مدير الفرع يرى فرعه وحده (يُرشَّح في المتحكم).
            'branches' => $this->whenLoaded('products', fn () => $this->products->map(fn (Product $p) => [
                'productId' => $p->id,
                'branchId' => $p->branch_id,
                'branchName' => $p->branch?->name,
                'sellingPrice' => (float) $p->selling_price,
                'costPrice' => (float) $p->cost_price,
                'minStockLevel' => (float) $p->min_stock_level,
                'currentStock' => (float) $p->current_stock,
                'isActive' => (bool) $p->is_active,
            ])->values()),
            'linkedBranchIds' => $this->whenLoaded('products', fn () => $this->products->pluck('branch_id')->values()),
            'variants' => self::collection($this->whenLoaded('variants')),
        ];
    }
}
