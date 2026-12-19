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

    /** فلاتر الشاشة التي يتبعها التصدير أيضاً — انظر Product::scopeFilteredBy(). */
    private const LIST_FILTERS = ['search', 'category_id', 'status', 'stock', 'days', 'ids'];

    public function index(Request $request, BuildServiceCommissionEditorsAction $editors, ResolveReservedStockAction $reserveStock): Response
    {
        Gate::authorize('viewAny', Product::class);

        $branchId = $this->viewScope($request);

        $items = Product::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->select('products.*')
            ->withStockParts()
            ->with(['category', 'unit', 'purchaseUnit', 'branchService'])
            ->filteredBy($request->only(self::LIST_FILTERS))
            // تاسك 269: كمية المرتَّب بها حين يُختار «الأكثر/الأقل مبيعاً».
            ->when(in_array($request->input('stock'), ['top', 'least'], true), fn ($q) => $q
                ->addSelect(['sold_qty' => Product::soldSince(Product::filterSince($request->only(self::LIST_FILTERS)))]))
            ->orderBy('name')
            ->paginate(12);

        // تاسك 276: المحجوز لفواتير الخدمات غير المسدّدة — لصفوف الصفحة وحدها.
        $reserved = $reserveStock->handle($items->getCollection()->modelKeys());
        $items->getCollection()->each(fn (Product $p) => $p->setAttribute('reserved_qty', $reserved->get($p->id, 0.0)));

        // تاسك 272: للراكد، الفرع الأكثر استهلاكاً للبطاقة في المدّة نفسها — يُقترح نقله إليه.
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
            $items->getCollection()->each(function (Product $p) use ($consumers) {
                $top = $consumers->get($p->product_master_id)?->first(fn ($c) => (int) $c->branchId !== $p->branch_id);
                $p->setAttribute('top_consumer', $top ? ['branchId' => (int) $top->branchId, 'branch' => $top->branch, 'qty' => round((float) $top->qty, 2)] : null);
            });
        }

        // تاسك 237: فئات فرع المستخدم (العامة + ما يشمله)؛ السوبر أدمن يرى الكل
        // بفروعها، فيصفّيها نموذج المنتج بالفروع المختارة (تاسك 262).
        $categories = ProductCategory::productFormOptionsFor($request->user()->roleName->isSuperAdmin() ? null : $request->user()->branchId);

        $units = ProductUnit::query()
            ->orderBy('name')
            ->get(['id', 'name']);

        // المنتج المربوط بخدمة: نافذتا العمولات كما في شاشة الخدمات — لمن يدير الخدمات وحده.
        $role = $request->user()->roleName;
        $linked = $items->getCollection()->pluck('branchService')->filter();
        $commissionEditors = $role?->isSuperAdmin() || $role?->isBranchAdmin()
            ? $editors->handle($linked->pluck('branch_id'), $linked->pluck('id'))
            : null;

        return Inertia::render('inventory/products/index', [
            'items' => ProductResource::collection($items),
            'commissionEditors' => $commissionEditors,
            'stats' => $this->stats($branchId, $request->input('days')),
            'categories' => $categories,
            'units' => $units,
            // تاسك 72: نطاق التصدير/الاستيراد. السوبر أدمن وحده يختار الفرع،
            // ومدير الفرع يُقال له اسم فرعه بدل أن يُخيَّر فيما لا خيار فيه.
            'branches' => $this->isSuperAdmin($request)
                ? Branch::query()->active()->orderBy('name')->get(['id', 'name'])
                : null,
            // تاسك 261: فروع بطاقة المنتج في نافذة «تعديل منتج» — النافذة تضع ?master= في الرابط
            // فتبقى الصفوف محدّثةً بعد كل تعديلٍ أو ربطٍ منها.
            'masterBranches' => $this->isSuperAdmin($request) && $request->filled('master')
                ? fn () => ProductMasterResource::make(ProductMaster::with('products.branch:id,name,vat_rate_override')->findOrFail($request->integer('master')))->resolve()
                : null,
            // تاسك 265: «العرض الموحّد» — صفٌّ لكل بطاقة وعمودٌ لرصيد كل فرع؛ كمياتٌ فقط يراها
            // موظفو الفروع المرتبطة (أجوبة 17/12).
            // تاسك 266: نسبة التنبيه (الأصفر) من الإعدادات العامة.
            'stockWarningPct' => (float) Setting::get('stock_warning_pct', null, 50),
            // تاسك 267: «طلب نقل إلى فرعي» من خلية الرصيد — لمن يملك طلب النقل.
            'canRequestTransfer' => Gate::allows('create', StockTransfer::class),
            // تاسك 273: التحديد والتعديل الجماعي لمن يعدّل المنتجات (ProductPolicy::update).
            // تاسك 275: أعمدة الجدول كما رتّبها المستخدم وأخفاها.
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
     * البطاقات التي يراها النطاق (فرع المدير أو فلتر السوبر أدمن) بالفلاتر نفسها، ورصيدها في كل فروعها.
     *
     * @return array{branches: mixed, rows: array{data: list<mixed>, meta: array<string, int|null>}}
     */
    private function unifiedStock(Request $request, ?int $branchId): array
    {
        $page = Product::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->filteredBy($request->only(self::LIST_FILTERS))
            ->whereNotNull('product_master_id')
            ->groupBy('product_master_id')
            ->selectRaw('product_master_id, min(name) as name, min(sku) as sku')
            ->reorder() // ترتيب «الأكثر/الأقل مبيعاً» لكل صفّ لا يصحّ على البطاقة المجمَّعة.
            ->orderBy('name')
            ->paginate(12);

        $stocks = Product::query()
            ->whereIn('product_master_id', collect($page->items())->pluck('product_master_id'))
            ->get(['product_master_id', 'branch_id', 'current_stock', 'min_stock_level'])
            ->groupBy('product_master_id');

        return [
            'branches' => Branch::query()->active()->orderBy('name')->get(['id', 'name']),
            'rows' => $this->pagedProp($page, fn (Product $row) => [
                'masterId' => $row->product_master_id,
                'name' => $row->name,
                'sku' => $row->sku,
                'stocks' => $stocks[$row->product_master_id]->mapWithKeys(fn (Product $p) => [$p->branch_id => ['stock' => (float) $p->current_stock, 'min' => (float) $p->min_stock_level]]),
                'total' => (float) $stocks[$row->product_master_id]->sum('current_stock'),
            ]),
        ];
    }

    /**
     * تاسك 270: بطاقات أعلى الشاشة على نطاق الفروع وحده (لا البحث ولا الفئة). البيع شاملٌ للضريبة
     * (تاسك 37) فيُقوَّم صافياً بضريبة كل فرع، والربح المتوقع (في الصفحة) = البيع الصافي − التكلفة. النافدة
     * وتحت الحدّ والراكد بتعريفات فلتر 269 نفسها، فرقم البطاقة = عدد صفوف الفلتر.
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
            // البطاقة الرئيسية = منتجٌ واحد في كل فروعه؛ صفٌّ بلا بطاقة يُعدّ وحده.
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

        $action->handle($request->validated(), $request->branchIds());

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

    /** «بيع كخدمة»: المنتج يظهر في شاشة الموظف بسعره ونسبة العمولة المُدخلة. */
    public function sellAsService(SellProductAsServiceRequest $request, Product $product, SellProductAsServiceAction $action): RedirectResponse
    {
        Gate::authorize('update', $product);

        $action->handle($product, $request->filled('commission_pct') ? $request->float('commission_pct') : null);

        return back(fallback: route('inventory.products.index'))->with('success', 'أصبح المنتج متاحاً في نقطة البيع');
    }

    /** العكس: يعود منتجاً فقط ويختفي من شاشة الموظف — الفواتير المفتوحة تكمل. */
    public function stopSellingAsService(Product $product, SellProductAsServiceAction $action): RedirectResponse
    {
        Gate::authorize('update', $product);

        $action->stop($product);

        return back(fallback: route('inventory.products.index'))->with('success', 'أُوقف بيع المنتج في نقطة البيع');
    }

    /**
     * تاسك 272: النقل يطلبه المستلم (StockTransferPolicy)، فاقتراح نقل الراكد تنبيهٌ لفرعٍ آخر
     * يفتح له «طلب نقل» بالبطاقة، والاعتماد والتسليم كما هما.
     */
    public function suggestTransfer(Product $product, Branch $branch): RedirectResponse
    {
        Gate::authorize('view', $product);
        abort_if($product->product_master_id === null || $branch->id === $product->branch_id, 422);

        StockTransferNotification::toBranch(
            $branch->id,
            'اقتراح نقل منتج راكد',
            "لدى {$product->branch->name} {$product->current_stock} من «{$product->name}» بلا بيع — اطلبوا نقله إليكم.",
            route('inventory.stock-transfers.index', ['request_master' => $product->product_master_id]),
        );

        return back()->with('success', "أُرسل الاقتراح إلى {$branch->name}");
    }

    /** تاسك 273: معاينةٌ (JSON) ثم اعتماد — الإجراء نفسه، والاعتماد وحده يكتب. */
    public function bulk(BulkProductsRequest $request, BulkUpdateProductsAction $action): JsonResponse|RedirectResponse
    {
        $products = Product::with('branch:id,name')->findMany($request->validated('ids'));
        $products->each(fn (Product $p) => Gate::authorize('update', $p));

        $rows = $action->handle($products, $request->validated(), ! $request->boolean('preview'));

        return $request->boolean('preview')
            ? response()->json(['rows' => $rows])
            : back()->with('success', 'تم تطبيق التعديل على '.count($rows).' صفّاً');
    }

    /** تاسك 273: ملصقات باركود المحدَّد — الباركود، أو الرمز حين لا باركود. */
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
     * تاسك 72: منتجات النطاق الذي يملكه المستخدم كورقة Excel — فرعه وحده، أو
     * الفرع الذي يرشّحه فلتر السوبر أدمن (وكل الفروع حين لا يرشّح شيئاً).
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

    /** ما الذي سيفعله استيراد هذه الورقة — يُقرأ ويُعرض ثم يُلغى قبل أن يُكتب. */
    public function importPreview(Request $request): JsonResponse
    {
        Gate::authorize('create', Product::class);

        $branchId = $this->importBranchId($request);

        return $this->previewImport($request, fn (bool $dryRun) => new ProductsImport($branchId, $dryRun, $this->isSuperAdmin($request)));
    }

    /** استيراد ورقة المنتجات إلى فرعٍ واحد: إضافة وتحديث بمفتاح (sku, branch_id). */
    public function import(Request $request): JsonResponse
    {
        Gate::authorize('create', Product::class);

        $branchId = $this->importBranchId($request);

        return $this->commitImport($request, fn (bool $dryRun) => new ProductsImport($branchId, $dryRun, $this->isSuperAdmin($request)));
    }

    /** ورقة فارغة بعناوين هذا الاستيراد وصفٌّ مثال. */
    public function importTemplate(): BinaryFileResponse
    {
        Gate::authorize('create', Product::class);

        return Excel::download(
            new ImportTemplateExport((new ProductsExport)->headings(), [
                ['P-000001', 'ورق A4', 'قرطاسية', 'قطعة', '12.00', '18.00', '10', '', 'بالقطعة', 'كرتون', '12', 1, '', ''],
            ]),
            'products-template.xlsx',
        );
    }

    private function isSuperAdmin(Request $request): bool
    {
        return (bool) $request->user()?->roleName?->isSuperAdmin();
    }

    /**
     * الفرع الذي تُقرأ منه الشاشة والتصدير: مدير الفرع مثبَّتٌ على فرعه، والسوبر
     * أدمن يرى الجميع ما لم يرشّح فرعاً بـ`?branch=`.
     */
    private function viewScope(Request $request): ?int
    {
        if (! $this->isSuperAdmin($request)) {
            return $request->user()?->branchId;
        }

        return $request->filled('branch') ? (int) $request->input('branch') : null;
    }

    /**
     * الفرع الذي يهبط عليه الاستيراد. `products.branch_id` إلزامي، وعمود «الفرع»
     * في ملفّ التصدير للقراءة وحده — فالوجهة تأتي من الطلب: فرع مدير الفرع، أو
     * الفرع الذي يسمّيه السوبر أدمن صراحةً في نافذة الاستيراد. ولا استيراد بلا
     * وجهةٍ منطوقة: صفوفٌ تهبط على فرعٍ لم يُذكر أسوأ من رفضٍ مفهوم.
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
