<?php

namespace App\Actions\Product;

use App\Models\Branch;
use App\Models\Product;
use Illuminate\Support\Collection;

/**
 * Task 268: before buying — the surplus of the same card in other branches, to be requested as an
 * internal transfer. Surplus = balance − reorder level − reserved (Task 276), and only positive
 * ones show, from the branches linked to the product's own (Task 309). A hint only.
 */
class ResolveTransferSurplusAction
{
    /**
     * @param  Collection<int, Product>  $products  Branch rows (id, branch_id, product_master_id)
     * @return Collection<int, list<array{branch: string, qty: float}>> productId ⇒ branches with a surplus (empty if none), largest first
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

        $links = Branch::links();

        return $products
            ->mapWithKeys(fn (Product $p) => [$p->id => ($surplus[$p->product_master_id] ?? collect())
                ->whereIn('branchId', $links[$p->branch_id] ?? [])
                ->values()
                ->all()]);
    }
}
