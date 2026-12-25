<?php

namespace App\Actions\Product;

use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Task 273: bulk edit. Preview and approval go through the same computation, and approval writes
 * through UpdateProductAction/CreateProductAction so every row is recorded in the activity log
 * (LogsActivity).
 */
class BulkUpdateProductsAction
{
    public function __construct(private readonly SellProductAsServiceAction $sellAsService) {}

    /**
     * @param  Collection<int, Product>  $products
     * @param  array<string, mixed>  $data
     * @return list<array{name: string, branch: string, before: string, after: string}>
     */
    public function handle(Collection $products, array $data, bool $commit): array
    {
        return DB::transaction(fn () => match ($data['action']) {
            'branches' => $this->link($products, $data['branch_ids'], $commit),
            'pos_enable', 'pos_disable' => $this->togglePosSale($products, $data['action'] === 'pos_enable', $data['commission_pct'] ?? null, $commit),
            default => $products->map(fn (Product $p) => $this->change($p, $data, $commit))->all(),
        });
    }

    /**
     * Task 289: start or stop selling in the POS. Rows already in the wanted state are left out, so
     * enabling never rewrites the commission of a product that is already on sale.
     *
     * @param  Collection<int, Product>  $products
     */
    private function togglePosSale(Collection $products, bool $enable, int|float|string|null $commissionPct, bool $commit): array
    {
        $onSale = fn (Product $p) => $p->branchService !== null && $p->branchService->product_sale_stopped_at === null;
        $pct = $commissionPct === null ? null : (float) $commissionPct;

        return $products->loadMissing('branchService')
            ->reject(fn (Product $p) => $onSale($p) === $enable)
            ->map(function (Product $p) use ($enable, $pct, $commit) {
                $after = 'غير مفعّل';
                if ($enable) {
                    // Without a rate, a product stopped earlier keeps the commissions it had (Task 277).
                    $after = 'مفعّل — '.match (true) {
                        $pct !== null => "عمولة {$pct}%",
                        $p->branchService !== null => 'العمولات السابقة',
                        default => 'العمولة الأساسية',
                    }.($p->is_active ? '' : ' (المنتج موقوف، لن يظهر حتى يُفعَّل)');
                }

                $row = ['name' => $p->name, 'branch' => $p->branch->name, 'before' => $enable ? 'غير مفعّل' : 'مفعّل', 'after' => $after];
                if ($commit) {
                    $enable ? $this->sellAsService->handle($p, $pct) : $this->sellAsService->stop($p);
                }

                return $row;
            })->values()->all();
    }

    /** @param array<string, mixed> $data */
    private function change(Product $product, array $data, bool $commit): array
    {
        [$field, $value] = match ($data['action']) {
            'category' => ['category_id', (int) $data['category_id']],
            // ponytail: a negative amount does not bring the price below zero — it is clamped, and
            // the preview shows it.
            'price' => [$data['field'], max(0, round($data['mode'] === 'percent'
                ? $product->{$data['field']} * (1 + $data['amount'] / 100)
                : $product->{$data['field']} + $data['amount'], 2))],
            'min_stock' => ['min_stock_level', (float) $data['min_stock_level']],
            'activate', 'deactivate' => ['is_active', $data['action'] === 'activate'],
        };

        if ($field === 'category_id' && ! ProductCategory::query()->whereKey($value)->visibleToBranch($product->branch_id)->exists()) {
            throw ValidationException::withMessages(['category_id' => "الفئة لا تشمل فرع {$product->branch->name}."]);
        }

        $row = ['name' => $product->name, 'branch' => $product->branch->name, 'before' => $this->show($field, $product->{$field}), 'after' => $this->show($field, $value)];
        if ($commit) {
            app(UpdateProductAction::class)->handle($product, [$field => $value]);
        }

        return $row;
    }

    /**
     * Link the card to branches it is not linked to, with the selected row's prices and minimum
     * (260).
     *
     * @param  Collection<int, Product>  $products
     * @param  array<int, int>  $branchIds
     */
    private function link(Collection $products, array $branchIds, bool $commit): array
    {
        $names = Branch::query()->pluck('name', 'id');

        return $products->whereNotNull('product_master_id')->unique('product_master_id')->flatMap(function (Product $p) use ($branchIds, $commit, $names) {
            $missing = array_values(array_diff($branchIds, Product::query()->where('product_master_id', $p->product_master_id)->pluck('branch_id')->all()));
            if ($commit && $missing) {
                app(CreateProductAction::class)->handle([
                    'product_master_id' => $p->product_master_id,
                    ...$p->only(['cost_price', 'selling_price', 'price_tiers', 'min_stock_level']),
                    'is_active' => true,
                ], $missing);
            }

            return array_map(fn (int $id) => ['name' => $p->name, 'branch' => $names[$id], 'before' => 'غير مربوط', 'after' => 'مربوط بسعر '.$p->selling_price], $missing);
        })->values()->all();
    }

    private function show(string $field, mixed $value): string
    {
        return match ($field) {
            'category_id' => (string) ProductCategory::query()->whereKey($value)->value('name'),
            'is_active' => $value ? 'نشط' : 'موقوف',
            default => (string) (float) $value,
        };
    }
}
