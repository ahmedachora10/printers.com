<?php

namespace App\Actions\Product;

use App\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CreateProductAction
{
    /**
     * One master card and one row per branch — the first row creates the card (Product::creating)
     * and the rest are linked to it, so every branch carries the same SKU. Price, minimum,
     * activation and cost belong to each branch.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, int>  $branchIds
     * @return Collection<int, Product>
     */
    public function handle(array $data, array $branchIds): Collection
    {
        $data['min_stock_level'] = $data['min_stock_level'] ?? 0;

        return DB::transaction(function () use ($data, $branchIds) {
            $masterId = $data['product_master_id'] ?? null;

            return collect($branchIds)->map(function (int $branchId) use ($data, &$masterId) {
                // Task 260: a branch that was unlinked gets its row restored with its movements —
                // UNIQUE(sku, branch_id) includes the deleted ones.
                $trashed = $masterId ? Product::onlyTrashed()->where('product_master_id', $masterId)->where('branch_id', $branchId)->first() : null;
                if ($trashed) {
                    $trashed->fill($data)->restore();

                    return $trashed;
                }

                $product = Product::create([...$data, 'product_master_id' => $masterId, 'branch_id' => $branchId]);
                $masterId = $product->product_master_id;

                return $product;
            });
        });
    }
}
