<?php

namespace App\Http\Controllers;

use App\Actions\Product\CreateProductAction;
use App\Actions\ProductMaster\BulkLinkProductMastersAction;
use App\Actions\ProductMaster\CreateProductVariantsAction;
use App\Actions\ProductMaster\DeleteProductMasterAction;
use App\Http\Requests\ProductMaster\BulkLinkProductMastersRequest;
use App\Http\Requests\ProductMaster\LinkProductMasterRequest;
use App\Http\Requests\ProductMaster\StoreProductMasterImagesRequest;
use App\Http\Requests\ProductMaster\StoreProductVariantsRequest;
use App\Http\Requests\ProductMaster\UpdateProductMasterRequest;
use App\Http\Resources\ProductMaster\ProductMasterResource;
use App\Models\Branch;
use App\Models\ProductCategory;
use App\Models\ProductMaster;
use App\Models\ProductUnit;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Master product cards (answers 10 December). Creation goes through the product form itself
 * (ProductController::store), which creates the card and its branch rows together.
 */
class ProductMasterController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', ProductMaster::class);

        $user = $request->user();
        $superAdmin = (bool) $user->roleName?->isSuperAdmin();
        // A branch manager does not see other branches' prices or balances.
        // Task 302: nor the cards of other branches, until the super admin links them to theirs.
        $inBranch = fn ($q) => $q->whereHas('products', fn ($q) => $q->where('branch_id', $user->branchId));
        $branchRows = fn ($q) => $q->with('branch:id,name,vat_rate_override')->when(! $superAdmin, fn ($q) => $q->where('branch_id', $user->branchId))->orderBy('branch_id');

        $masters = ProductMaster::query()
            ->whereNull('variant_of_id')
            ->when(! $superAdmin, fn ($q) => $q->where(fn ($q) => $inBranch($q)->orWhereHas('variants', $inBranch)))
            ->filteredBy($request->only(['search', 'category_id']))
            ->with([
                'category:id,name', 'unit:id,name', 'media',
                'products' => $branchRows,
                'variants' => fn ($q) => $q->when(! $superAdmin, $inBranch)->orderBy('id')->with(['category:id,name', 'unit:id,name', 'products' => $branchRows]),
            ])
            ->orderBy('name')
            ->paginate(15)
            ->withQueryString();

        return Inertia::render('inventory/product-masters/index', [
            'masters' => ProductMasterResource::collection($masters),
            'categories' => ProductCategory::productFormOptionsFor($superAdmin ? null : $user->branchId),
            'units' => ProductUnit::query()->orderBy('name')->get(['id', 'name']),
            'branches' => $superAdmin ? Branch::query()->active()->orderBy('name')->get(['id', 'name']) : null,
            // "Select all" takes every card matching the search on all pages, variants included.
            'allIds' => $superAdmin ? $this->matchingIds($request) : [],
            'myBranchId' => $superAdmin ? null : $user->branchId,
            'canEdit' => $superAdmin,
            'stockWarningPct' => (float) Setting::get('stock_warning_pct', null, 50),
            'filters' => $request->only(['search', 'category_id']),
        ]);
    }

    public function update(UpdateProductMasterRequest $request, ProductMaster $productMaster): RedirectResponse
    {
        Gate::authorize('update', $productMaster);

        DB::transaction(fn () => $productMaster->update($request->validated()));

        return back()->with('success', 'تم تحديث البطاقة في كل الفروع');
    }

    /** Link the card to one or more branches — the super admin alone (Task 302). */
    public function link(LinkProductMasterRequest $request, ProductMaster $productMaster, CreateProductAction $action): RedirectResponse
    {
        Gate::authorize('update', $productMaster);

        $action->handle(['product_master_id' => $productMaster->id, ...$request->safe()->except('branch_ids')], $request->branchIds());

        return back()->with('success', 'تم ربط المنتج بالفرع');
    }

    /** Link the selected cards to the chosen branches — previewed first, then approved. */
    public function bulkLink(BulkLinkProductMastersRequest $request, BulkLinkProductMastersAction $action): JsonResponse|RedirectResponse
    {
        $preview = $request->boolean('preview');
        $rows = $action->handle(
            $request->validated('ids'),
            $request->validated('branch_ids'),
            $request->filled('source_branch_id') ? $request->integer('source_branch_id') : null,
            ! $preview,
        );

        return $preview
            ? response()->json(['rows' => $rows])
            : back()->with('success', 'تم الربط: '.count($rows).' صفّاً');
    }

    /** @return list<int> */
    private function matchingIds(Request $request): array
    {
        $parents = ProductMaster::query()->whereNull('variant_of_id')->filteredBy($request->only(['search', 'category_id']))->select('id');

        return ProductMaster::query()->whereIn('id', $parents)->orWhereIn('variant_of_id', $parents)->pluck('id')->all();
    }

    public function storeVariants(StoreProductVariantsRequest $request, ProductMaster $productMaster, CreateProductVariantsAction $action): RedirectResponse
    {
        Gate::authorize('update', $productMaster);

        $action->handle($productMaster, $request->validated('variants'));

        return back()->with('success', 'تمت إضافة المتغيّرات');
    }

    public function storeImages(StoreProductMasterImagesRequest $request, ProductMaster $productMaster): RedirectResponse
    {
        Gate::authorize('update', $productMaster);

        foreach ($request->file('images') as $file) {
            $productMaster->addMedia($file)->toMediaCollection('images');
        }

        return back()->with('success', 'تم رفع الصور');
    }

    /**
     * Task 263: delete along with variants and branch rows — refused if sold, purchased or
     * transferred.
     */
    public function destroy(ProductMaster $productMaster, DeleteProductMasterAction $action): RedirectResponse
    {
        Gate::authorize('update', $productMaster);

        $action->handle($productMaster);

        return back()->with('success', 'تم حذف البطاقة');
    }

    /** The alternative when deletion is refused: "stop in all branches". */
    public function deactivate(ProductMaster $productMaster, DeleteProductMasterAction $action): RedirectResponse
    {
        Gate::authorize('update', $productMaster);

        $action->deactivate($productMaster);

        return back()->with('success', 'أُوقف المنتج في كل الفروع');
    }

    public function destroyImage(ProductMaster $productMaster, Media $media): RedirectResponse
    {
        Gate::authorize('update', $productMaster);
        abort_unless($media->model_type === $productMaster->getMorphClass() && (int) $media->model_id === $productMaster->id, 404);

        $media->delete();

        return back()->with('success', 'تم حذف الصورة');
    }
}
