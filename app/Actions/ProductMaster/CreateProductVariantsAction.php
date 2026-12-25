<?php

namespace App\Actions\ProductMaster;

use App\Actions\Product\CreateProductAction;
use App\Models\Product;
use App\Models\ProductMaster;
use Illuminate\Support\Facades\DB;

/**
 * Card variants: each is a card with its own SKU that inherits the parent's category, unit and
 * selling method, and is linked to the parent's own branches with each branch's price, cost and
 * minimum — so it sells immediately wherever the parent does.
 */
class CreateProductVariantsAction
{
    public function __construct(private readonly CreateProductAction $createProduct) {}

    /** @param  list<array{color?: string|null, size?: string|null, sku?: string|null}>  $variants */
    public function handle(ProductMaster $parent, array $variants): void
    {
        DB::transaction(function () use ($parent, $variants) {
            $branchRows = $parent->products()->get();

            foreach ($variants as $variant) {
                $master = ProductMaster::create([
                    ...$parent->only(ProductMaster::INHERITED),
                    'variant_of_id' => $parent->id,
                    'color' => $variant['color'] ?? null,
                    'size' => $variant['size'] ?? null,
                    'sku' => $variant['sku'] ?? null,
                    'created_by' => auth()->id(),
                ]);

                $branchRows->each(fn (Product $row) => $this->createProduct->handle([
                    'product_master_id' => $master->id,
                    ...$row->only(['cost_price', 'selling_price', 'price_tiers', 'min_stock_level', 'is_active']),
                ], [$row->branch_id]));
            }
        });
    }
}
