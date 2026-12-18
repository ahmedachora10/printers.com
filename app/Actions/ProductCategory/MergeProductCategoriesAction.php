<?php

namespace App\Actions\ProductCategory;

use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductMaster;
use Illuminate\Support\Facades\DB;

/**
 * تاسك 262(ب) — «دمج الفئات»: منتجات المكرّرات وبطاقاتها تنتقل إلى الرئيسية ثم تُحذف المكرّرات،
 * بلا مسّ للمخزون والحركات. نطاق الرئيسية يتّسع ليشمل فروع المكرّرات (وعامةٌ بينها تجعلها عامة)،
 * فلا يخرج منتجٌ عن نطاق فئته.
 */
class MergeProductCategoriesAction
{
    /** @param list<int> $sourceIds */
    public function handle(ProductCategory $target, array $sourceIds): void
    {
        DB::transaction(function () use ($target, $sourceIds) {
            $sources = ProductCategory::with('branches:id')->findMany($sourceIds);

            // قبل الحذف: products.category_id بـ cascadeOnDelete.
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
