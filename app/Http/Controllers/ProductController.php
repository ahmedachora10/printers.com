<?php

namespace App\Http\Controllers;

use App\Actions\BranchService\BuildServiceCommissionEditorsAction;
use App\Actions\Product\BulkUpdateProductsAction;
use App\Actions\Product\CreateProductAction;
use App\Actions\Product\DeleteProductAction;
use App\Actions\Product\ResolveReservedStockAction;
use App\Actions\Product\SellProductAsServiceAction;
use App\Actions\Product\UpdateProductAction;
use App\Enums\StockTransferStatusEnum;
use App\Exports\ImportTemplateExport;
use App\Exports\ProductsExport;
use App\Http\Controllers\Concerns\BuildsPagedProps;
use App\Http\Controllers\Concerns\RunsExcelImports;
use App\Http\Requests\Product\BulkProductsRequest;
use App\Http\Requests\Product\SaveBarcodeTemplatesRequest;
use App\Http\Requests\Product\SellProductAsServiceRequest;
use App\Http\Requests\Product\StoreProductRequest;
use App\Http\Requests\Product\UpdateProductRequest;
use App\Http\Resources\Product\ProductResource;
use App\Http\Resources\ProductMaster\ProductMasterResource;
use App\Imports\ProductsImport;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductMaster;
use App\Models\ProductUnit;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\User;
use App\Notifications\StockTransferNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ProductController extends Controller
{
    use BuildsPagedProps, RunsExcelImports;

    /** The screen filters the export follows as well — see Product::scopeFilteredBy(). */
    private const LIST_FILTERS = ['search', 'category_id', 'status', 'stock', 'days', 'ids'];

    public function index(Request $request, BuildServiceCommissionEditorsAction $editors, ResolveReservedStockAction $reserveStock): Response
    {
        Gate::authorize('viewAny', Product::class);

        $seesCosts = $request->user()->seesProductCosts();
        // Task 312: "sold below cost" would tell the hidden cost.
        if (! $seesCosts && $request->input('stock') === 'below_cost') {
            $request->merge(['stock' => null]);
        }

        $branchId = $this->viewScope($request);

        $items = Product::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->select('products.*')
            ->withStockParts()
            ->with(['category', 'unit', 'purchaseUnit', 'branchService'])
            ->filteredBy($request->only(self::LIST_FILTERS))
            // Task 269: the quantity sorted by when "best/least selling" is chosen.
            ->when(in_array($request->input('stock'), ['top', 'least'], true), fn ($q) => $q
                ->addSelect(['sold_qty' => Product::soldSince(Product::filterSince($request->only(self::LIST_FILTERS)))]))
            ->orderBy('name')
            ->paginate(12);

        // Task 276: reserved for unpaid service invoices — for the page's rows only.
        $reserved = $reserveStock->handle($items->getCollection()->modelKeys());
        $items->getCollection()->each(fn (Product $p) => $p->setAttribute('reserved_qty', $reserved->get($p->id, 0.0)));

        // Task 272: for slow-moving stock, the branch that consumed the card most over the same
        // period — suggested as the transfer destination.
        if ($request->input('stock') === 'stagnant') {
            $consumers = Product::query()
                ->join('branches', 'branches.id', '=', 'products.branch_id')
                ->whereIn('product_master_id', $items->pluck('product_master_id')->filter())
                ->where($sold = Product::soldSince(Product::filterSince($request->only(self::LIST_FILTERS))), '>', 0)
                ->select('products.product_master_id', 'products.branch_id as branchId', 'branches.name as branch')
                ->selectSub($sold, 'qty')
                ->orderByDesc('qty')
                ->get()
                ->groupBy('product_master_id');
            // Task 309: a transfer is suggested to a linked branch only.
            $links = Branch::links();
            $items->getCollection()->each(function (Product $p) use ($consumers, $links) {
                $top = $consumers->get($p->product_master_id)?->first(fn ($c) => in_array((int) $c->branchId, $links[$p->branch_id] ?? [], true));
                $p->setAttribute('top_consumer', $top ? ['branchId' => (int) $top->branchId, 'branch' => $top->branch, 'qty' => round((float) $top->qty, 2)] : null);
            });
        }

        // Task 237: the categories of the user's branch (general + those covering it); the super
        // admin sees all with their branches, and the product form filters them by the chosen
        // branches (Task 262).
        $categories = ProductCategory::productFormOptionsFor($request->user()->roleName->isSuperAdmin() ? null : $request->user()->branchId);

        $units = ProductUnit::query()
            ->orderBy('name')
            ->get(['id', 'name']);

        // A product linked to a service: the two commission dialogs as on the services screen —
        // only for whoever manages services.
        $role = $request->user()->roleName;
        $linked = $items->getCollection()->pluck('branchService')->filter();
        $commissionEditors = $role?->isSuperAdmin() || $role?->isBranchAdmin()
            ? $editors->handle($linked->pluck('branch_id'), $linked->pluck('id'))
            : null;

        return Inertia::render('inventory/products/index', [
            'items' => ProductResource::collection($items),
            'commissionEditors' => $commissionEditors,
            'stats' => [
                ...$this->stats($branchId, $request->input('days')),
                ...($seesCosts ? [] : ['costValue' => null, 'saleValue' => null, 'stagnantValue' => null]),
            ],
            'canSeeCosts' => $seesCosts,
            'canAdjustStock' => Gate::allows('create', StockMovement::class),
            'canViewTransfers' => Gate::allows('viewAny', StockTransfer::class),
            'categories' => $categories,
            'units' => $units,
            // Task 72: the export/import scope. Only the super admin picks the branch; a branch
            // manager is told their branch's name instead of being offered a choice that does not
            // exist.
            'branches' => $this->isSuperAdmin($request)
                ? Branch::query()->active()->orderBy('name')->get(['id', 'name'])
                : null,
            // Task 261: the branches of the product card in the "edit product" dialog — the dialog
            // puts ?master= in the URL so the rows stay fresh after every edit or link made from
            // it.
            'masterBranches' => $this->isSuperAdmin($request) && $request->filled('master')
                ? fn () => ProductMasterResource::make(ProductMaster::with('products.branch:id,name,vat_rate_override')->findOrFail($request->integer('master')))->resolve()
                : null,
            // Task 265: the "unified view" — a row per card listing each linked branch's
            // balance; quantities only, visible to employees of the linked branches (answers
            // 17/12). Task 266: the alert percentage (yellow) comes from the shared settings.
            'stockWarningPct' => (float) Setting::get('stock_warning_pct', null, 50),
            // Task 267: "request a transfer to my branch" from the balance cell — for whoever may
            // request a transfer.
            'canRequestTransfer' => Gate::allows('create', StockTransfer::class),
            // Task 273: bulk edit, and with it whatever is the managers' alone: deleting, selling in the
            // POS, export and import, and the master cards.
            // Task 275: the table columns as the user ordered and hid them.
            'columnPrefs' => $request->user()->table_columns['products'] ?? null,
            'canBulkEdit' => $request->user()->roleName->isSuperAdmin() || $request->user()->roleName->isBranchAdmin(),
            'unified' => $request->input('view') === 'unified' ? $this->unifiedStock($request, $branchId) : null,
            'ownBranchName' => $this->isSuperAdmin($request)
                ? null
                : $request->user()?->workBranch()?->name,
            'filters' => [
                ...$request->only(self::LIST_FILTERS),
                'branch' => $request->input('branch'),
                'view' => $request->input('view'),
            ],
        ]);
    }

    /**
     * The cards the scope sees (the manager's branch or the super admin's filter) under the same
     * filters, with their balance in all their branches.
     *
     * @return array{data: list<mixed>, meta: array<string, int|null>}
     */
    private function unifiedStock(Request $request, ?int $branchId): array
    {
        $page = Product::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->filteredBy($request->only(self::LIST_FILTERS))
            ->whereNotNull('product_master_id')
            ->groupBy('product_master_id')
            ->selectRaw('product_master_id, min(name) as name, min(sku) as sku')
            ->reorder() // The per-row "best/least selling" sort does not apply to a grouped card.
            ->orderBy('name')
            ->paginate(12);

        $stocks = Product::query()
            ->whereIn('product_master_id', collect($page->items())->pluck('product_master_id'))
            ->with('branch:id,name')
            ->orderBy('branch_id')
            ->get(['product_master_id', 'branch_id', 'current_stock', 'min_stock_level'])
            ->groupBy('product_master_id');

        return $this->pagedProp($page, fn (Product $row) => [
            'masterId' => $row->product_master_id,
            'name' => $row->name,
            'sku' => $row->sku,
            // Task 308: the linked branches alone, listed under each other.
            'stocks' => $stocks[$row->product_master_id]->map(fn (Product $p) => [
                'branchId' => $p->branch_id,
                'branch' => $p->branch?->name,
                'stock' => (float) $p->current_stock,
                'min' => (float) $p->min_stock_level,
            ])->values(),
            'total' => (float) $stocks[$row->product_master_id]->sum('current_stock'),
        ]);
    }

    /**
     * Task 270: the cards at the top of the screen follow the branch scope alone (not search or
     * category). Selling prices include VAT (Task 37), so they are valued net at each branch's
     * rate, and expected profit (on the page) = net sale − cost. Out-of-stock, below-minimum and
     * slow-moving use the very definitions of filter 269, so a card's number = the filter's row
     * count.
     *
     * @return array<string, float|int>
     */
    private function stats(?int $branchId, mixed $days): array
    {
        $scope = fn () => Product::query()->when($branchId, fn ($q) => $q->where('products.branch_id', $branchId));

        $value = $scope()
            ->join('branches', 'branches.id', '=', 'products.branch_id')
            ->where('products.current_stock', '>', 0)
            ->selectRaw('COALESCE(SUM(current_stock * cost_price), 0) as cost')
            ->selectRaw('COALESCE(SUM(current_stock * selling_price / (1 + branches.vat_rate_override / 100.0)), 0) as sale')
            ->toBase()
            ->first();

        return [
            // A master card = one product across all its branches; a row without a card counts on
            // its own.
            'products' => (int) $scope()->toBase()
                ->selectRaw('COUNT(DISTINCT product_master_id) + SUM(CASE WHEN product_master_id IS NULL THEN 1 ELSE 0 END) as n')
                ->value('n'),
            'costValue' => round((float) $value->cost, 2),
            'saleValue' => round((float) $value->sale, 2),
            'outCount' => $scope()->filteredBy(['stock' => 'out'])->count(),
            'lowCount' => $scope()->filteredBy(['stock' => 'low'])->count(),
            'stagnantValue' => round((float) $scope()->filteredBy(['stock' => 'stagnant', 'days' => $days])->sum(DB::raw('current_stock * cost_price')), 2),
            'pendingTransfers' => StockTransfer::query()
                ->whereIn('status', [StockTransferStatusEnum::REQUESTED, StockTransferStatusEnum::IN_TRANSIT])
                ->when($branchId, fn ($q) => $q->where(fn ($q) => $q->where('from_branch_id', $branchId)->orWhere('to_branch_id', $branchId)))
                ->count(),
        ];
    }

    public function store(StoreProductRequest $request, CreateProductAction $action): RedirectResponse
    {
        Gate::authorize('create', Product::class);

        // Task 312: whoever does not see costs creates it at zero, and the branch manager fills it in.
        $action->handle($request->validated() + ['cost_price' => 0], $request->branchIds());

        return back(fallback: route('inventory.products.index'))->with('success', 'تم إضافة المنتج بنجاح');
    }

    public function update(UpdateProductRequest $request, Product $product, UpdateProductAction $action): RedirectResponse
    {
        Gate::authorize('update', $product);

        $action->handle($product, $request->validated());

        return back(fallback: route('inventory.products.index'))->with('success', 'تم تحديث المنتج بنجاح');
    }

    public function destroy(Product $product, DeleteProductAction $action): RedirectResponse
    {
        Gate::authorize('delete', $product);

        $action->handle($product);

        return back(fallback: route('inventory.products.index'))->with('success', 'تم حذف المنتج بنجاح');
    }

    /**
     * "Sell as a service": the product appears on the employee screen at its price with the entered
     * commission rate.
     */
    public function sellAsService(SellProductAsServiceRequest $request, Product $product, SellProductAsServiceAction $action): RedirectResponse
    {
        Gate::authorize('update', $product);

        $action->handle($product, $request->filled('commission_pct') ? $request->float('commission_pct') : null);

        return back(fallback: route('inventory.products.index'))->with('success', 'أصبح المنتج متاحاً في نقطة البيع');
    }

    /**
     * The reverse: it becomes a product only and leaves the employee screen — open invoices
     * complete.
     */
    public function stopSellingAsService(Product $product, SellProductAsServiceAction $action): RedirectResponse
    {
        Gate::authorize('update', $product);

        $action->stop($product);

        return back(fallback: route('inventory.products.index'))->with('success', 'أُوقف بيع المنتج في نقطة البيع');
    }

    /**
     * Task 272: a transfer is requested by the receiver (StockTransferPolicy), so suggesting a
     * transfer of slow-moving stock alerts another branch and opens "request transfer" for it with
     * the card; approval and shipping stay as they are.
     */
    public function suggestTransfer(Product $product, Branch $branch): RedirectResponse
    {
        Gate::authorize('view', $product);
        abort_unless($product->product_master_id !== null && $product->branch->linkedBranches()->whereKey($branch->id)->exists(), 422);

        StockTransferNotification::toBranch(
            $branch->id,
            'اقتراح نقل منتج راكد',
            "لدى {$product->branch->name} {$product->current_stock} من «{$product->name}» بلا بيع — اطلبوا نقله إليكم.",
            route('inventory.stock-transfers.index', ['request_master' => $product->product_master_id]),
        );

        return back()->with('success', "أُرسل الاقتراح إلى {$branch->name}");
    }

    /** Task 273: a preview (JSON) then approval — the same action, and only approval writes. */
    public function bulk(BulkProductsRequest $request, BulkUpdateProductsAction $action): JsonResponse|RedirectResponse
    {
        $products = Product::with('branch:id,name')->findMany($request->validated('ids'));
        $products->each(fn (Product $p) => Gate::authorize('update', $p));

        $rows = $action->handle($products, $request->validated(), ! $request->boolean('preview'));

        return $request->boolean('preview')
            ? response()->json(['rows' => $rows])
            : back()->with('success', 'تم تطبيق التعديل على '.count($rows).' صفّاً');
    }

    /** Task 273: barcode labels for the selection — the barcode, or the SKU when there is none. */
    public function barcodes(Request $request): Response
    {
        Gate::authorize('viewAny', Product::class);

        return Inertia::render('inventory/products/barcodes', [
            'products' => Product::query()
                ->whereIn('id', (array) $request->input('ids'))
                ->when(! $this->isSuperAdmin($request), fn ($q) => $q->where('branch_id', $request->user()->branchId))
                ->orderBy('name')
                ->get(['id', 'name', 'sku', 'barcode', 'selling_price'])
                ->map(fn (Product $p) => ['id' => $p->id, 'name' => $p->name, 'code' => $p->barcode ?: $p->sku, 'price' => (float) $p->selling_price]),
            'templates' => json_decode((string) Setting::get('barcode_templates'), true) ?? [],
            'canSaveTemplates' => ! $request->user()->managesProducts(),
        ]);
    }

    public function saveBarcodeTemplates(SaveBarcodeTemplatesRequest $request): RedirectResponse
    {
        Setting::set('barcode_templates', json_encode($request->validated('templates'), JSON_UNESCAPED_UNICODE));

        return back()->with('success', 'تم حفظ القوالب');
    }

    public function toggleStatus(Product $product, UpdateProductAction $action): RedirectResponse
    {
        Gate::authorize('update', $product);

        $action->handle($product, ['is_active' => ! $product->is_active]);

        return back(fallback: route('inventory.products.index'))->with('success', 'تم تحديث حالة المنتج بنجاح');
    }

    /**
     * Task 72: the products of the user's own scope as an Excel sheet — their branch alone, or the
     * branch chosen by the super admin's filter (all branches when nothing is filtered).
     */
    public function export(Request $request): BinaryFileResponse
    {
        Gate::authorize('viewAny', Product::class);

        $branchId = $this->viewScope($request);

        return Excel::download(
            new ProductsExport($branchId, $request->only(self::LIST_FILTERS)),
            'products-'.($branchId ? 'branch-'.$branchId.'-' : '').now()->format('Y-m-d').'.xlsx',
        );
    }

    /**
     * What importing this sheet would do — read, shown, then rolled back before anything is
     * written.
     */
    public function importPreview(Request $request): JsonResponse
    {
        Gate::authorize('create', Product::class);

        $branchId = $this->importBranchId($request);

        return $this->previewImport($request, fn (bool $dryRun) => new ProductsImport($branchId, $dryRun, $this->isSuperAdmin($request)));
    }

    /** Import the products sheet into one branch: add and update by the (sku, branch_id) key. */
    public function import(Request $request): JsonResponse
    {
        Gate::authorize('create', Product::class);

        $branchId = $this->importBranchId($request);

        return $this->commitImport($request, fn (bool $dryRun) => new ProductsImport($branchId, $dryRun, $this->isSuperAdmin($request)));
    }

    /** An empty sheet with this import's headings and an example row. */
    public function importTemplate(): BinaryFileResponse
    {
        Gate::authorize('create', Product::class);

        return Excel::download(
            new ImportTemplateExport((new ProductsExport)->headings(), [
                ['P-000001', 'ورق A4', 'قرطاسية', 'قطعة', '12.00', '18.00', '10', '', 'بالقطعة', 'كرتون', '12', 1, '', '50', 1, '10'],
            ]),
            'products-template.xlsx',
        );
    }

    private function isSuperAdmin(Request $request): bool
    {
        return (bool) $request->user()?->roleName?->isSuperAdmin();
    }

    /**
     * The branch the screen and export read from: a branch manager is pinned to theirs, and the
     * super admin sees all unless filtering one with `?branch=`.
     */
    private function viewScope(Request $request): ?int
    {
        if (! $this->isSuperAdmin($request)) {
            return $request->user()?->branchId;
        }

        return $request->filled('branch') ? (int) $request->input('branch') : null;
    }

    /**
     * The branch the import lands on. `products.branch_id` is mandatory and the "branch" column in
     * the export file is read-only — so the destination comes from the request: the branch
     * manager's branch, or the one the super admin names explicitly in the import dialog. No import
     * without a stated destination: rows landing on a branch nobody mentioned are worse than an
     * understandable refusal.
     */
    private function importBranchId(Request $request): int
    {
        if ($this->isSuperAdmin($request)) {
            $request->validate(
                ['branch' => ['required', 'integer', 'exists:branches,id']],
                ['branch.required' => 'اختر الفرع الذي ستُضاف إليه المنتجات.'],
            );

            return (int) $request->input('branch');
        }

        /** @var User $user */
        $user = $request->user();

        return $user->branchId ?? throw ValidationException::withMessages([
            'branch' => 'حسابك غير مرتبط بفرع، فلا وجهة للاستيراد.',
        ]);
    }
}
