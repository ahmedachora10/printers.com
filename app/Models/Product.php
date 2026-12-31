<?php

namespace App\Models;

use App\Actions\Product\SellProductAsServiceAction;
use App\Enums\PurchaseOrderStatusEnum;
use App\Enums\ServicePricingTypeEnum;
use App\Enums\StockMovementTypeEnum;
use App\Enums\StockTransferStatusEnum;
use Carbon\CarbonInterface;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory, LogsActivity, SoftDeletes;

    /**
     * Client answers (question 2): a log of every edit to the product and who made it — price and
     * cost above all. The balance is derived from movements (which have their own log), so it is
     * not logged here.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logExcept(['current_stock'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('inventory');
    }

    /**
     * The linked branch service follows the product on every save — from the edit dialog, the
     * status button and the import alike — and is disabled when it is deleted.
     */
    /** Rows written from the card itself — not sent back to it. */
    private static bool $fromMaster = false;

    /** @template T @param callable(): T $callback @return T */
    public static function fromMaster(callable $callback): mixed
    {
        $previous = self::$fromMaster;
        self::$fromMaster = true;

        try {
            return $callback();
        } finally {
            self::$fromMaster = $previous;
        }
    }

    protected static function booted(): void
    {
        // Every branch row has a card: the one given, or the one its SKU/name matches, or a new one
        // made from it. Shared fields are taken from the card, not the row.
        static::creating(function (Product $product): void {
            $master = $product->product_master_id !== null
                ? ProductMaster::findOrFail($product->product_master_id)
                : ProductMaster::resolveFor($product);

            if (static::withTrashed()->where('product_master_id', $master->id)->where('branch_id', $product->branch_id)->exists()) {
                throw ValidationException::withMessages(['name' => "المنتج «{$master->name}» موجودٌ في هذا الفرع."]);
            }

            $product->product_master_id = $master->id;
            $product->fill($master->only(ProductMaster::SHARED));
        });

        // Editing a shared field on a branch row = editing the card, so it applies to all its
        // branches.
        static::updated(function (Product $product): void {
            if (! self::$fromMaster && $product->product_master_id !== null && $product->wasChanged(ProductMaster::SHARED)) {
                $product->master->update($product->only(ProductMaster::SHARED));
            }
        });

        // Not on every stock movement: recalculateStock() saves the product too.
        static::saved(function (Product $product): void {
            if ($product->wasChanged(['name', 'pricing_type', 'selling_price', 'price_tiers', 'cost_price', 'is_active', 'deleted_at'])) {
                app(SellProductAsServiceAction::class)->sync($product);
            }
        });
        static::deleted(fn (Product $product) => app(SellProductAsServiceAction::class)->sync($product));
    }

    protected $fillable = [
        'product_master_id',
        'branch_id',
        'category_id',
        'unit_id',
        'pricing_type',
        'purchase_unit_id',
        'purchase_unit_factor',
        'sku',
        'name',
        'cost_price',
        'selling_price',
        'price_tiers',
        'min_stock_level',
        'barcode',
        'is_active',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['pricing_type' => 'unit'];

    protected $casts = [
        'pricing_type' => ServicePricingTypeEnum::class,
        'purchase_unit_factor' => 'float',
        'cost_price' => 'decimal:2',
        'selling_price' => 'decimal:2',
        // Task 241: price tiers by quantity — App\Support\PriceTiers.
        'price_tiers' => 'array',
        // Stock quantities are decimal since Task 51 — a product priced by the square meter is
        // deducted in fractions of a meter. They are read as float rather than decimal:2 because
        // they are figures for computation, not amounts for display.
        'min_stock_level' => 'float',
        'current_stock' => 'float',
        'is_active' => 'boolean',
    ];

    /** @return BelongsTo<ProductMaster, $this> */
    public function master(): BelongsTo
    {
        return $this->belongsTo(ProductMaster::class, 'product_master_id');
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<ProductCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'category_id');
    }

    /** @return BelongsTo<ProductUnit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class, 'unit_id');
    }

    /**
     * The purchase unit — optional, and its factor is how many stock units it holds (carton = 12
     * pieces).
     *
     * @return BelongsTo<ProductUnit, $this>
     */
    public function purchaseUnit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class, 'purchase_unit_id');
    }

    /** The factor converting the purchase unit to the stock unit — 1 when there is no purchase unit. */
    public function purchaseFactor(): float
    {
        return $this->purchase_unit_id !== null && $this->purchase_unit_factor > 0 ? $this->purchase_unit_factor : 1.0;
    }

    /**
     * "By the square meter" — derived from `pricing_type` since products also gained linear
     * pricing. It remains for reading only, so that whoever asks about square alone does not change
     * (the two dimensions, the "m²" unit in reports and purchase requests).
     */
    public function getIsSqmAttribute(): bool
    {
        return $this->pricing_type === ServicePricingTypeEnum::Sqm;
    }

    /**
     * The branch service through which the product is sold from the employee screen — one or none.
     *
     * @return HasOne<BranchService, $this>
     */
    public function branchService(): HasOne
    {
        return $this->hasOne(BranchService::class);
    }

    /** On sale in the employee POS: linked to a service that was not stopped. */
    public function isSoldInPos(): bool
    {
        return $this->branchService !== null && $this->branchService->product_sale_stopped_at === null;
    }

    /** @return HasMany<StockMovement, $this> */
    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    /**
     * Recompute the cached current_stock from the immutable ledger.
     * current_stock is read-only everywhere else — only this method writes it.
     */
    public function recalculateStock(): void
    {
        $this->forceFill([
            'current_stock' => round((float) $this->stockMovements()->sum('qty'), 2),
        ])->save();
    }

    /**
     * "In transit" to this row: what was handed over from another branch and whose receipt is not
     * approved yet — shown next to the balance and not part of it.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeWithInTransit(Builder $query): void
    {
        $query->addSelect(['in_transit' => StockTransferLine::query()
            ->join('stock_transfers', 'stock_transfers.id', '=', 'stock_transfer_lines.stock_transfer_id')
            ->where('stock_transfers.status', StockTransferStatusEnum::IN_TRANSIT->value)
            ->whereColumn('stock_transfers.to_branch_id', 'products.branch_id')
            ->whereColumn('stock_transfer_lines.product_master_id', 'products.product_master_id')
            ->selectRaw('COALESCE(SUM(stock_transfer_lines.shipped_qty), 0)')]);
    }

    /**
     * Task 276: the parts of the balance shown next to it — in transit, on order from suppliers
     * (what remains of the sent purchase orders, in stock units), and damaged (the sum of the
     * "damaged / waste" movements). "Reserved" is computed in PHP with the same formula as the
     * deduction: ResolveReservedStockAction.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeWithStockParts(Builder $query): void
    {
        $query->withInTransit()->addSelect([
            'on_order' => PurchaseOrderLine::query()
                ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_lines.po_id')
                ->whereNull('purchase_orders.deleted_at')
                ->whereIn('purchase_orders.status', [PurchaseOrderStatusEnum::SENT, PurchaseOrderStatusEnum::PARTIAL])
                ->whereColumn('purchase_order_lines.product_id', 'products.id')
                ->selectRaw('COALESCE(SUM((ordered_qty - received_qty) * unit_factor), 0)'),
            'damaged' => self::damagedSum(),
        ]);
    }

    /** The damaged quantity: what was recorded as damaged less what was taken back (Task 306). */
    private static function damagedSum(): Builder
    {
        return StockMovement::query()
            ->whereColumn('stock_movements.product_id', 'products.id')
            ->whereIn('type', [StockMovementTypeEnum::DAMAGE_OUT, StockMovementTypeEnum::DAMAGE_RETURN])
            ->selectRaw('COALESCE(-SUM(qty), 0)');
    }

    public function damagedQty(): float
    {
        return round((float) self::query()->whereKey($this->id)->select(['damaged' => self::damagedSum()])->value('damaged'), 2);
    }

    /**
     * The products screen's filters — read by the screen and the export alike, so the file contains
     * what is seen.
     *
     * @param  Builder<$this>  $query
     * @param  array<string, mixed>  $filters
     */
    public function scopeFilteredBy(Builder $query, array $filters): void
    {
        $search = $filters['search'] ?? null;

        $query
            ->when(filled($search), fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', '%'.$search.'%')
                ->orWhere('sku', 'like', '%'.$search.'%')))
            // Task 273: "export selected".
            ->when(filled($filters['ids'] ?? null), fn ($q) => $q->whereIn('products.id', (array) $filters['ids']))
            ->when(filled($filters['category_id'] ?? null), fn ($q) => $q->where('category_id', (int) $filters['category_id']))
            ->when(filled($filters['status'] ?? null), fn ($q) => $q->where('is_active', (bool) $filters['status']))
            ->when(filled($filters['stock'] ?? null), fn ($q) => $this->applyStockFilter($q, $filters['stock'], self::filterSince($filters)));
    }

    /**
     * Task 269/272: the start of the period for "stagnant" and "best/least selling" —
     * 30/60/90/180/365 days (answers of 17/12).
     *
     * @param  array<string, mixed>  $filters
     */
    public static function filterSince(array $filters): CarbonInterface
    {
        $days = (int) ($filters['days'] ?? 0);

        return now()->subDays(in_array($days, [60, 90, 180, 365], true) ? $days : 30);
    }

    /**
     * The net that left the row by sale or by consumption in a service since $since (returns are
     * subtracted).
     */
    public static function soldSince(CarbonInterface $since): Builder
    {
        return StockMovement::query()
            ->whereColumn('stock_movements.product_id', 'products.id')
            ->whereIn('type', [StockMovementTypeEnum::SALE_OUT, StockMovementTypeEnum::RETURN_IN])
            ->where('created_at', '>=', $since)
            ->selectRaw('COALESCE(-SUM(qty), 0)');
    }

    /**
     * Task 269: the "stock status" filter. A card is measured by its rows in the active branches;
     * the selling price includes VAT (Task 37), so it is compared to the cost plus the branch's
     * VAT.
     *
     * @param  Builder<$this>  $query
     */
    private function applyStockFilter(Builder $query, string $state, CarbonInterface $since): void
    {
        $siblings = fn () => DB::table('products as p2')
            ->whereColumn('p2.product_master_id', 'products.product_master_id')
            ->whereNull('p2.deleted_at')
            ->whereIn('p2.branch_id', Branch::query()->active()->select('id'));
        $sold = self::soldSince($since);

        match ($state) {
            'out' => $query->where('current_stock', '<=', 0),
            'low' => $query->where('current_stock', '>', 0)->whereColumn('current_stock', '<=', 'min_stock_level'),
            'stagnant' => $query->where('current_stock', '>', 0)->whereDoesntHave('stockMovements', fn ($q) => $q
                ->where('type', StockMovementTypeEnum::SALE_OUT)->where('created_at', '>=', $since)),
            // Task 298: the very "damaged" figure under the balance — all time.
            'damaged' => $query->where(self::damagedSum(), '>', 0),
            'top', 'least' => $query->where($sold, '>', 0)->orderBy($sold, $state === 'top' ? 'desc' : 'asc'),
            'partial' => $query->where($siblings()->selectRaw('count(*)'), '<', Branch::query()->active()->count()),
            'price_diff' => $query->where($siblings()->selectRaw('count(distinct p2.selling_price)'), '>', 1),
            'below_cost' => $query->whereRaw('products.selling_price < products.cost_price * (1 + (select vat_rate_override from branches where branches.id = products.branch_id) / 100.0)'),
            'no_movement' => $query->whereDoesntHave('stockMovements'),
            default => null,
        };
    }
}
