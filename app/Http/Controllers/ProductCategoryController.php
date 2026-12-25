<?php

namespace App\Http\Controllers;

use App\Actions\ProductCategory\CreateProductCategoryAction;
use App\Actions\ProductCategory\DeleteProductCategoryAction;
use App\Actions\ProductCategory\MergeProductCategoriesAction;
use App\Actions\ProductCategory\UpdateProductCategoryAction;
use App\Exports\ImportTemplateExport;
use App\Exports\ProductCategoriesExport;
use App\Http\Controllers\Concerns\RunsExcelImports;
use App\Http\Requests\ProductCategory\MergeProductCategoriesRequest;
use App\Http\Requests\ProductCategory\StoreProductCategoryRequest;
use App\Http\Resources\ProductCategory\ProductCategoryResource;
use App\Imports\ProductCategoriesImport;
use App\Models\Branch;
use App\Models\ProductCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ProductCategoryController extends Controller
{
    use RunsExcelImports;

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', ProductCategory::class);

        $isSuper = $request->user()->roleName->isSuperAdmin();

        // Task 237: each branch sees the active general ones + those covering it (and its own
        // disabled ones — Task 240). The super admin sees all and narrows by branch ("global" = the
        // general ones only).
        $items = ProductCategory::query()
            ->with(['branches:id,name', 'stoppedBranches:id'])
            ->when(! $isSuper, fn ($q) => $q->managedListFor((int) $request->user()->branchId))
            ->when($isSuper, fn ($q) => $q->inBranchFilter($request->input('branch_id')))
            ->filteredBy($request->only(['search', 'status']))
            ->orderBy('name')
            ->paginate(15)
            ->withQueryString();

        return Inertia::render('product-categories/index', [
            'items' => ProductCategoryResource::collection($items),
            // Task 287: where a deleted category's products can move to — the whole list, not the page.
            'moveTargets' => $isSuper
                ? ProductCategory::query()->where('is_active', true)->with('branches:id,name')->orderBy('name')->get(['id', 'name'])
                : null,
            'branches' => $isSuper ? Branch::query()->active()->orderBy('name')->get(['id', 'name']) : null,
            'filters' => [
                'search' => $request->input('search'),
                'status' => $request->input('status'),
                'branch_id' => $isSuper ? $request->input('branch_id') : null,
            ],
        ]);
    }

    public function store(StoreProductCategoryRequest $request, CreateProductCategoryAction $action): RedirectResponse
    {
        Gate::authorize('create', ProductCategory::class);

        $action->handle($request->validated());

        return back(fallback: route('product-categories.index'))->with('success', 'تم إنشاء فئة المنتج بنجاح');
    }

    public function update(StoreProductCategoryRequest $request, ProductCategory $productCategory, UpdateProductCategoryAction $action): RedirectResponse
    {
        Gate::authorize('update', $productCategory);

        $action->handle($productCategory, $request->validated());

        return back(fallback: route('product-categories.index'))->with('success', 'تم تحديث فئة المنتج بنجاح');
    }

    public function destroy(ProductCategory $productCategory, DeleteProductCategoryAction $action): RedirectResponse
    {
        Gate::authorize('delete', $productCategory);

        $action->handle($productCategory);

        return back(fallback: route('product-categories.index'))->with('success', 'تم حذف فئة المنتج بنجاح');
    }

    /** Task 262(b): merge duplicates into a primary category. */
    public function merge(MergeProductCategoriesRequest $request, MergeProductCategoriesAction $action): RedirectResponse
    {
        Gate::authorize('merge', ProductCategory::class);

        $action->handle(ProductCategory::findOrFail($request->integer('target_id')), $request->validated('source_ids'));

        return back(fallback: route('product-categories.index'))->with('success', 'تم نقل المنتجات وحذف الفئات المنقولة');
    }

    public function toggleStatus(ProductCategory $productCategory, UpdateProductCategoryAction $action): RedirectResponse
    {
        Gate::authorize('update', $productCategory);

        $action->handle($productCategory, ['is_active' => ! $productCategory->is_active]);

        return back(fallback: route('product-categories.index'))->with('success', 'تم تحديث حالة فئة المنتج بنجاح');
    }

    /**
     * Task 72: product categories as an Excel sheet — what the user sees: all categories for the
     * super admin, general + their branch's for a branch manager (Task 237).
     */
    public function export(Request $request): BinaryFileResponse
    {
        Gate::authorize('viewAny', ProductCategory::class);

        return Excel::download(
            new ProductCategoriesExport($request->only(['search', 'status']), $this->branchScope($request)),
            'product-categories-'.now()->format('Y-m-d').'.xlsx',
        );
    }

    /**
     * What importing this sheet would do — read, shown, then rolled back before anything is
     * written.
     */
    public function importPreview(Request $request): JsonResponse
    {
        Gate::authorize('create', ProductCategory::class);

        return $this->previewImport($request, fn (bool $dryRun) => new ProductCategoriesImport($dryRun, $this->branchScope($request)));
    }

    /** Import the categories sheet: add and update by matching name, no deletion. */
    public function import(Request $request): JsonResponse
    {
        Gate::authorize('create', ProductCategory::class);

        return $this->commitImport($request, fn (bool $dryRun) => new ProductCategoriesImport($dryRun, $this->branchScope($request)));
    }

    /** An empty sheet with this import's headings and an example row. */
    public function importTemplate(): BinaryFileResponse
    {
        Gate::authorize('create', ProductCategory::class);

        return Excel::download(
            new ImportTemplateExport((new ProductCategoriesExport)->headings(), [
                ['قرطاسية', 1],
            ]),
            'product-categories-template.xlsx',
        );
    }

    /**
     * The branch manager's branch, or null for the super admin (all categories, and new ones are
     * general).
     */
    private function branchScope(Request $request): ?int
    {
        return $request->user()->roleName->isSuperAdmin() ? null : $request->user()->branchId;
    }
}
