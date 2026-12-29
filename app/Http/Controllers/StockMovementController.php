<?php

namespace App\Http\Controllers;

use App\Actions\StockMovement\RecordStockMovementAction;
use App\Enums\StockMovementTypeEnum;
use App\Http\Requests\StockMovement\StoreStockMovementRequest;
use App\Http\Resources\StockMovement\StockMovementResource;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class StockMovementController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', StockMovement::class);

        $branchId = auth()->user()->branchId ?? null;

        // Task 271: the product's balance after each movement — a running total over an unmodified
        // ledger, computed before the type and date filters so that hiding a movement does not
        // change the balance after it. Branch and product filters keep all of the product's
        // movements.
        $ledger = StockMovement::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($request->filled('product_id'), fn ($q) => $q->where('product_id', (int) $request->input('product_id')))
            ->select('*')
            ->selectRaw('ROUND(SUM(qty) OVER (PARTITION BY product_id ORDER BY created_at, id), 2) as balance_after');

        $items = StockMovement::query()
            ->fromSub($ledger, 'stock_movements')
            ->with(['product:id,name,sku', 'creator:id,name', 'reference' => fn (MorphTo $q) => $q->morphWith([StockTransfer::class => ['fromBranch:id,name', 'toBranch:id,name']])])
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->input('type')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('created_at', '>=', $request->input('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('created_at', '<=', $request->input('to')))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        $products = Product::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('name')
            ->get(['id', 'name']);

        $types = array_map(
            fn (StockMovementTypeEnum $type) => ['value' => $type->value, 'label' => $type->label()],
            StockMovementTypeEnum::cases(),
        );

        return Inertia::render('inventory/stock-movements/index', [
            'items' => StockMovementResource::collection($items),
            'products' => $products,
            'types' => $types,
            'filters' => [
                'product_id' => $request->input('product_id'),
                'type' => $request->input('type'),
                'from' => $request->input('from'),
                'to' => $request->input('to'),
            ],
        ]);
    }

    public function store(StoreStockMovementRequest $request, RecordStockMovementAction $action): RedirectResponse
    {
        Gate::authorize('create', StockMovement::class);

        $product = Product::findOrFail($request->integer('product_id'));

        Gate::authorize('update', $product);

        $type = StockMovementTypeEnum::from($request->input('type'));
        // A decimal quantity since Task 51 — integer() used to swallow the fraction of a square
        // meter.
        $qty = $request->float('qty');
        $attributes = $request->safe()->only(['unit_cost', 'notes']);

        // Task 306: "the number only" — what came back leaves again as an adjustment, so the balance
        // ends where it was. Silent: the stock never really dropped.
        $numberOnly = $type === StockMovementTypeEnum::DAMAGE_RETURN && $request->boolean('keep_stock');
        if ($numberOnly) {
            $attributes['notes'] ??= 'تعديل رقم التالف فقط';
        }

        DB::transaction(function () use ($action, $product, $type, $qty, $attributes, $numberOnly) {
            $action->handle($product, $type, $qty, $attributes);

            if ($numberOnly) {
                $action->handle($product, StockMovementTypeEnum::ADJUSTMENT_OUT, $qty, [...$attributes, 'silent' => true]);
            }
        });

        return back(fallback: route('inventory.products.index'))->with('success', 'تم تسجيل حركة المخزون بنجاح');
    }
}
