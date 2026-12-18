<?php

namespace App\Actions\Product;

use App\Models\Product;
use Illuminate\Support\Collection;

/**
 * تاسك 268: قبل الشراء — فائض البطاقة نفسها في الفروع الأخرى، ليُطلب نقلاً داخلياً. الفائض =
 * الرصيد − حد إعادة الطلب − المحجوز (تاسك 276)، ويظهر الموجب منه وحده. للتنبيه فقط.
 */
class ResolveTransferSurplusAction
{
    /**
     * @param  Collection<int, Product>  $products  صفوف الفروع (id، branch_id، product_master_id)
     * @return Collection<int, list<array{branch: string, qty: float}>> productId ⇒ الفروع ذات الفائض، الأكبر أولاً
     */
    public function handle(Collection $products): Collection
    {
        $siblings = Product::query()
            ->whereIn('product_master_id', $products->pluck('product_master_id')->filter()->unique())
            ->where('is_active', true)
            ->whereColumn('current_stock', '>', 'min_stock_level')
            ->whereHas('branch', fn ($q) => $q->where('is_active', true))
            ->with('branch:id,name')
            ->get(['id', 'branch_id', 'product_master_id', 'current_stock', 'min_stock_level']);

        $reserved = app(ResolveReservedStockAction::class)->handle($siblings->modelKeys());

        $surplus = $siblings
            ->map(fn (Product $p) => [
                'master' => $p->product_master_id,
                'branchId' => $p->branch_id,
                'branch' => $p->branch->name,
                'qty' => round($p->current_stock - $p->min_stock_level - ($reserved[$p->id] ?? 0), 2),
            ])
            ->filter(fn (array $row) => $row['qty'] > 0)
            ->sortByDesc('qty')
            ->groupBy('master');

        return $products
            ->mapWithKeys(fn (Product $p) => [$p->id => ($surplus[$p->product_master_id] ?? collect())
                ->where('branchId', '!=', $p->branch_id)
                ->map(fn (array $row) => ['branch' => $row['branch'], 'qty' => $row['qty']])
                ->values()
                ->all()])
            ->filter();
    }
}
