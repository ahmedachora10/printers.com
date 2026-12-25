<?php

namespace App\Actions\ProductCategory;

use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductMaster;
use Illuminate\Validation\ValidationException;

class DeleteProductCategoryAction
{
    /**
     * Task 287: refused while any card or branch row points at it, soft-deleted ones included:
     * products.category_id cascades, so it would erase those rows for good, and
     * product_masters.category_id does not, so it would fail in the database.
     */
    public function handle(ProductCategory $productCategory): bool
    {
        $cards = ProductMaster::withTrashed()->where('category_id', $productCategory->id);
        $rows = Product::withTrashed()->where('category_id', $productCategory->id);

        // Cards first: one product in three branches is one product to the user.
        $live = (clone $cards)->withoutTrashed()->count() ?: (clone $rows)->withoutTrashed()->count();

        if ($live > 0) {
            throw ValidationException::withMessages([
                'product_category' => "لا يمكن حذف الفئة، فهي مرتبطة بمنتجات (العدد: {$live}). انقلها إلى فئة أخرى أولاً، أو يدمج مدير النظام الفئة في غيرها بزر «دمج المحدَّدة».",
            ]);
        }

        if ($cards->exists() || $rows->exists()) {
            throw ValidationException::withMessages([
                'product_category' => 'الفئة مرتبطة بمنتجات محذوفة سابقاً يحتفظ النظام بسجلاتها. لإزالتها يدمجها مدير النظام في فئة أخرى بزر «دمج المحدَّدة».',
            ]);
        }

        return $productCategory->delete();
    }
}
