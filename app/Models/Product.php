<?php

namespace App\Models;

use App\Actions\Product\SellProductAsServiceAction;
use App\Enums\ServicePricingTypeEnum;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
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
    protected static function booted(): void
    {
        // لا عند كل حركة مخزون: recalculateStock() يحفظ المنتج أيضاً.
        static::saved(function (Product $product): void {
            if ($product->wasChanged(['name', 'pricing_type', 'selling_price', 'price_tiers', 'cost_price', 'is_active', 'deleted_at'])) {
                app(SellProductAsServiceAction::class)->sync($product);
            }
        });
        static::deleted(fn (Product $product) => app(SellProductAsServiceAction::class)->sync($product));
    }

    protected $fillable = [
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
            ->when(filled($filters['category_id'] ?? null), fn ($q) => $q->where('category_id', (int) $filters['category_id']))
            ->when(filled($filters['status'] ?? null), fn ($q) => $q->where('is_active', (bool) $filters['status']));
    }
}
