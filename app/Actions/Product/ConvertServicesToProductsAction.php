<?php

namespace App\Actions\Product;

use App\Actions\StockMovement\RecordStockMovementAction;
use App\Enums\StockMovementTypeEnum;
use App\Models\BranchService;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductUnit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * «تحويل إلى منتجات» — صفٌّ لكل خدمة من النافذة: تُربط بمنتجٍ قائم (بالسعر
 * والتكلفة المعتمدَين في النافذة، فيسريان على الاثنين) أو يُنشأ لها منتجٌ جديد
 * من بياناتها، ثم {@see SellProductAsServiceAction::adopt()} يربطها بالصف نفسه،
 * ثم الرصيد الافتتاحي إن أُدخل. كل الصفوف في معاملة واحدة: صفٌّ مرفوض يُلغي الدفعة.
 */
class ConvertServicesToProductsAction
{
    public function __construct(
        private readonly SellProductAsServiceAction $sellAsService,
        private readonly CreateProductAction $createProduct,
        private readonly UpdateProductAction $updateProduct,
        private readonly RecordStockMovementAction $recordStock,
    ) {}

    /**
     * @param  list<array{branch_service_id: int, product_id?: int|null, category_id?: int|null, unit_id?: int|null, sku?: string|null, selling_price: float, cost_price: float, opening_stock?: float|null}>  $rows
     * @return list<Product>
     */
    public function handle(array $rows): array
    {
        return DB::transaction(fn () => array_map(fn (array $row) => $this->convert($row), $rows));
    }

    /**
     * ما تحتاجه النافذة لفرعٍ واحد — ويقرأ قائمةَ المنتجات أيضاً نافذةُ خامات
     * الخدمة (تاسك 50): منتجات الفرع النشطة، والفئات التي يراها، والوحدات.
     *
     * @return array{products: Collection<int, array<string, mixed>>, productCategories: Collection<int, ProductCategory>, productUnits: Collection<int, ProductUnit>}
     */
    public static function options(int $branchId): array
    {
        $products = Product::query()
            ->where('branch_id', $branchId)
            ->where('is_active', true)
            ->with('unit:id,name')
            ->withExists('branchService as linked')
            ->orderBy('name')
            ->get(['id', 'name', 'sku', 'unit_id', 'pricing_type', 'selling_price', 'cost_price'])
            ->map(fn (Product $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                // المنتج المسعّر بالمتر المربع يُستهلك بالمتر، وغيره بوحدته.
                'unitName' => $p->is_sqm ? 'متر مربع' : $p->unit?->name,
                'isSqm' => (bool) $p->is_sqm,
                'pricingType' => $p->pricing_type->value,
                'sellingPrice' => (float) $p->selling_price,
                'costPrice' => (float) $p->cost_price,
                // مربوطٌ بخدمة من قبل — لا يُعرض للربط.
                'linked' => (bool) $p->linked,
            ])
            ->values();

        return [
            'products' => $products,
            'productCategories' => ProductCategory::query()->visibleToBranch($branchId)->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'productUnits' => ProductUnit::query()->orderBy('name')->get(['id', 'name']),
        ];
    }

    /** @param  array<string, mixed>  $row */
    private function convert(array $row): Product
    {
        $branchService = BranchService::with('serviceTemplate')->findOrFail($row['branch_service_id']);
        $prices = ['selling_price' => $row['selling_price'], 'cost_price' => $row['cost_price']];

        $product = filled($row['product_id'] ?? null)
            ? $this->updateProduct->handle(Product::findOrFail($row['product_id']), $prices)
            : $this->createProduct->handle([
                ...$prices,
                'name' => $branchService->serviceTemplate->name,
                'category_id' => $row['category_id'],
                'unit_id' => $row['unit_id'],
                'sku' => $row['sku'] ?? null,
                'pricing_type' => $branchService->pricing_type->value,
                'price_tiers' => $branchService->price_tiers,
                'is_active' => $branchService->is_active,
            ], [$branchService->branch_id])->first();

        $this->sellAsService->adopt($branchService, $product);

        $openingStock = round((float) ($row['opening_stock'] ?? 0), 2);

        if ($openingStock > 0) {
            $this->recordStock->handle($product, StockMovementTypeEnum::OPENING_STOCK, $openingStock, [
                'notes' => 'رصيد افتتاحي عند تحويل الخدمة إلى منتج',
            ]);
        }

        return $product->refresh();
    }
}
