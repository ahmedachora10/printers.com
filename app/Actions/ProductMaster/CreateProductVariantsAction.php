<?php

namespace App\Actions\ProductMaster;

use App\Actions\Product\CreateProductAction;
use App\Models\Product;
use App\Models\ProductMaster;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * متغيّرات البطاقة: كلٌّ بطاقةٌ برمزها ترث من أبيها الفئة والوحدة وطريقة البيع،
 * وتُربط بفروع الأب نفسها بسعر كل فرعٍ وتكلفته وحدّه — فتُباع فوراً حيث يُباع الأب.
 */
class CreateProductVariantsAction
{
    public function __construct(private readonly CreateProductAction $createProduct) {}

    /**
     * @param  list<array{color?: string|null, size?: string|null, sku?: string|null}>  $variants
     * @return Collection<int, ProductMaster>
     */
    public function handle(ProductMaster $parent, array $variants): Collection
    {
        return DB::transaction(function () use ($parent, $variants) {
            $branchRows = $parent->products()->get();

            return collect($variants)->map(function (array $variant) use ($parent, $branchRows) {
                $master = ProductMaster::create([
                    ...$parent->only(['category_id', 'unit_id', 'pricing_type', 'purchase_unit_id', 'purchase_unit_factor']),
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

                return $master;
            });
        });
    }
}
