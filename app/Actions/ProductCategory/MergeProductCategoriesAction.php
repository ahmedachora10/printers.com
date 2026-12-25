<?php

namespace App\Actions\ProductCategory;

use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductMaster;
use Illuminate\Support\Facades\DB;

/**
 * Task 262(b) — "merge categories": the duplicates' products and cards move to the primary one,
 * then the duplicates are deleted, without touching stock or movements. The primary's scope widens
 * to include the duplicates' branches (and a general one among them makes it general), so no
 * product falls outside its category's scope.
 */
class MergeProductCategoriesAction
{
    /** @param list<int> $sourceIds */
    public function handle(ProductCategory $target, array $sourceIds): void
    {
        DB::transaction(function () use ($target, $sourceIds) {
            $sources = ProductCategory::with('branches:id')->findMany($sourceIds);

            // Before deleting: products.category_id is cascadeOnDelete.
            Product::withTrashed()->whereIn('category_id', $sourceIds)->update(['category_id' => $target->id]);
            ProductMaster::withTrashed()->whereIn('category_id', $sourceIds)->update(['category_id' => $target->id]);

            if ($target->branches()->doesntExist() || $sources->contains(fn (ProductCategory $c) => $c->branches->isEmpty())) {
                $target->branches()->detach();
            } else {
                $target->branches()->syncWithoutDetaching($sources->flatMap->branchIds()->unique()->all());
            }

            ProductCategory::whereKey($sourceIds)->delete();
        });
    }
}
