<?php

namespace App\Actions\Product;

use App\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CreateProductAction
{
    /**
     * بطاقةٌ رئيسية واحدة وصفٌّ لكل فرع — الصف الأول ينشئ البطاقة
     * (Product::creating) وما بعده يُربط بها، فيحمل كلُّ الفروع رمزاً واحداً.
     * السعر والحد الأدنى والتفعيل والتكلفة ملك كل فرع.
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
                // تاسك 260: فرعٌ أُلغي ربطه يُسترجع صفّه بحركاته — UNIQUE(sku, branch_id) يشمل المحذوف.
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
