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
     * أجوبة العميل (السؤال 2): سجلٌّ بكل تعديلٍ على المنتج ومن أجراه — السعر
     * والتكلفة أولاً. الرصيد مشتقٌّ من الحركات (ولها سجلّها) فلا يُسجَّل هنا.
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
     * خدمة الفرع المربوطة تتبع المنتج عند كل حفظ — من نافذة التعديل وزر الحالة
     * والاستيراد معاً — وتُعطَّل بحذفه.
     */
    /** صفوفٌ تُكتب من البطاقة نفسها — لا تُعاد إليها. */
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
        // كل صفّ فرعٍ له بطاقة: المعطاة، أو التي يطابقها رمزه/اسمه، أو جديدة منه.
        // والحقول المشتركة تُؤخذ من البطاقة لا من الصف.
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

        // تعديل حقلٍ مشترك على صف فرع = تعديل البطاقة، فيسري على كل فروعها.
        static::updated(function (Product $product): void {
            if (! self::$fromMaster && $product->product_master_id !== null && $product->wasChanged(ProductMaster::SHARED)) {
                $product->master->update($product->only(ProductMaster::SHARED));
            }
        });

        // لا عند كل حركة مخزون: recalculateStock() يحفظ المنتج أيضاً.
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
        // تاسك 241: شرائح السعر حسب الكمية — App\Support\PriceTiers.
        'price_tiers' => 'array',
        // كميات المخزون عشرية منذ تاسك 51 — المنتج المسعّر بالمتر المربع يُخصم
        // بكسور المتر. تُقرأ float لا decimal:2 لأنها أرقام حساب لا مبالغ تُعرض.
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
     * وحدة الشراء — اختيارية، ومعاملها كم وحدةَ مخزونٍ فيها (كرتون = 12 قطعة).
     *
     * @return BelongsTo<ProductUnit, $this>
     */
    public function purchaseUnit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class, 'purchase_unit_id');
    }

    /** معامل تحويل وحدة الشراء إلى وحدة المخزون — 1 حين لا وحدة شراء. */
    public function purchaseFactor(): float
    {
        return $this->purchase_unit_id !== null && $this->purchase_unit_factor > 0 ? $this->purchase_unit_factor : 1.0;
    }

    /**
     * «بالمتر المربع» — مشتقٌّ من `pricing_type` منذ أن صار للمنتج تسعيرٌ طولي
     * أيضاً. يبقى للقراءة فقط كي لا يتغيّر من يسأل عن المربع وحده (المقاسان،
     * وحدة «م²» في التقارير وطلبات الشراء).
     */
    public function getIsSqmAttribute(): bool
    {
        return $this->pricing_type === ServicePricingTypeEnum::Sqm;
    }

    /**
     * خدمة الفرع التي يُباع بها المنتج من شاشة الموظف — واحدةٌ أو لا شيء.
     *
     * @return HasOne<BranchService, $this>
     */
    public function branchService(): HasOne
    {
        return $this->hasOne(BranchService::class);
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
     * «قيد النقل» إلى هذا الصف: ما سُلِّم من فرعٍ آخر ولم يُعتمد استلامه — يُعرض
     * بجانب الرصيد ولا يدخله.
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
     * تاسك 276: أجزاء الرصيد بجانبه — قيد النقل، والمطلوب من الموردين (المتبقي من أوامر
     * الشراء المرسلة بوحدة المخزون)، والتالف (مجموع حركات «تالف / هدر»). «المحجوز» يُحسب
     * في PHP بصيغة الصرف نفسها: ResolveReservedStockAction.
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
            'damaged' => StockMovement::query()
                ->whereColumn('stock_movements.product_id', 'products.id')
                ->where('type', StockMovementTypeEnum::DAMAGE_OUT)
                ->selectRaw('COALESCE(-SUM(qty), 0)'),
        ]);
    }

    /**
     * فلاتر شاشة المنتجات — تقرؤها الشاشة والتصدير معاً، فالملف يحوي ما يُرى.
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
            // تاسك 273: «تصدير المحدَّد».
            ->when(filled($filters['ids'] ?? null), fn ($q) => $q->whereIn('products.id', (array) $filters['ids']))
            ->when(filled($filters['category_id'] ?? null), fn ($q) => $q->where('category_id', (int) $filters['category_id']))
            ->when(filled($filters['status'] ?? null), fn ($q) => $q->where('is_active', (bool) $filters['status']))
            ->when(filled($filters['stock'] ?? null), fn ($q) => $this->applyStockFilter($q, $filters['stock'], self::filterSince($filters)));
    }

    /**
     * تاسك 269/272: بداية مدّة «الراكد» و«الأكثر/الأقل مبيعاً» — 30/60/90/180/365 يوماً (أجوبة 17/12).
     *
     * @param  array<string, mixed>  $filters
     */
    public static function filterSince(array $filters): CarbonInterface
    {
        $days = (int) ($filters['days'] ?? 0);

        return now()->subDays(in_array($days, [60, 90, 180, 365], true) ? $days : 30);
    }

    /** صافي ما خرج من الصفّ بيعاً أو استهلاكاً في خدمة منذ $since (المرتجع يُطرح). */
    public static function soldSince(CarbonInterface $since): Builder
    {
        return StockMovement::query()
            ->whereColumn('stock_movements.product_id', 'products.id')
            ->whereIn('type', [StockMovementTypeEnum::SALE_OUT, StockMovementTypeEnum::RETURN_IN])
            ->where('created_at', '>=', $since)
            ->selectRaw('COALESCE(-SUM(qty), 0)');
    }

    /**
     * تاسك 269: فلتر «حالة المخزون». البطاقة تُقاس بصفوفها في الفروع النشطة؛ سعر البيع شاملٌ
     * للضريبة (تاسك 37) فيُقارن بالتكلفة مضافاً إليها ضريبة الفرع.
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
            'top', 'least' => $query->where($sold, '>', 0)->orderBy($sold, $state === 'top' ? 'desc' : 'asc'),
            'partial' => $query->where($siblings()->selectRaw('count(*)'), '<', Branch::query()->active()->count()),
            'price_diff' => $query->where($siblings()->selectRaw('count(distinct p2.selling_price)'), '>', 1),
            'below_cost' => $query->whereRaw('products.selling_price < products.cost_price * (1 + (select vat_rate_override from branches where branches.id = products.branch_id) / 100.0)'),
            'no_movement' => $query->whereDoesntHave('stockMovements'),
            default => null,
        };
    }
}
