<?php

namespace App\Actions\ProductMaster;

use App\Actions\Product\CreateProductAction;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductMaster;
use Illuminate\Support\Facades\DB;

/**
 * Link many cards to one or more branches at once. Preview and approval go through the same
 * computation.
 */
class BulkLinkProductMastersAction
{
    public function __construct(private readonly CreateProductAction $create) {}

    /**
     * Each card takes its prices, minimum and active state from the source branch, or from its
     * first linked branch when the source does not carry it. A card linked to no branch is linked
     * stopped — at its last price if it was linked before, otherwise at 0 — so it is not sold
     * before someone prices it.
     *
     * @param  array<int, int>  $masterIds
     * @param  array<int, int>  $branchIds
     * @return list<array{name: string, branch: string, before: string, after: string}>
     */
    public function handle(array $masterIds, array $branchIds, ?int $sourceBranchId, bool $commit): array
    {
        $branches = Branch::query()->whereKey($branchIds)->orderBy('name')->pluck('name', 'id');

        return DB::transaction(fn () => ProductMaster::query()
            ->whereKey($masterIds)
            ->with(['products' => fn ($q) => $q->withTrashed()->orderBy('id')])
            ->orderBy('name')
            ->get()
            ->flatMap(function (ProductMaster $master) use ($branches, $sourceBranchId, $commit) {
                [$unlinked, $linked] = $master->products->partition(fn (Product $p) => $p->trashed());
                $missing = $branches->except($linked->pluck('branch_id')->all());

                if ($missing->isEmpty()) {
                    return [];
                }

                $source = $linked->firstWhere('branch_id', $sourceBranchId) ?? $linked->first() ?? $unlinked->last();
                $active = $source !== null && ! $source->trashed() && $source->is_active;

                if ($commit) {
                    $this->create->handle([
                        'product_master_id' => $master->id,
                        ...($source?->only(['cost_price', 'selling_price', 'price_tiers', 'min_stock_level']) ?? ['cost_price' => 0, 'selling_price' => 0]),
                        'is_active' => $active,
                    ], $missing->keys()->all());
                }

                return $missing->map(fn (string $branch) => [
                    'name' => $master->name,
                    'branch' => $branch,
                    'before' => 'غير مربوط',
                    'after' => 'مربوط بسعر '.(float) $source?->selling_price.($active ? '' : ' (موقوف)'),
                ])->values()->all();
            })->values()->all());
    }
}
