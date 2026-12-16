<?php

namespace App\Models;

use App\Enums\ServicePricingTypeEnum;
use App\Support\ArabicName;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * البطاقة الرئيسية للمنتج — مشتركةٌ بين الفروع، يعدّلها مدير النظام. كل فرعٍ
 * مربوط له صفٌّ في `products` تُكتب عليه الحقول المشتركة ({@see SHARED}) عند
 * كل حفظ، فيبقى كل قارئٍ لـ`products` كما هو.
 */
class ProductMaster extends Model implements HasMedia
{
    use InteractsWithMedia, LogsActivity, SoftDeletes;

    /** ما يُنسخ من البطاقة إلى صفّ كل فرع — والباقي (السعر، الحد الأدنى، التفعيل، التكلفة) ملك الفرع. */
    public const SHARED = ['name', 'sku', 'barcode', 'category_id', 'unit_id', 'pricing_type', 'purchase_unit_id', 'purchase_unit_factor'];

    /** ما يرثه المتغيّر من أبيه عند كل تعديل. */
    public const INHERITED = ['category_id', 'unit_id', 'pricing_type', 'purchase_unit_id', 'purchase_unit_factor'];

    protected $fillable = [
        'variant_of_id',
        'name',
        'sku',
        'barcode',
        'category_id',
        'unit_id',
        'pricing_type',
        'purchase_unit_id',
        'purchase_unit_factor',
        'description',
        'color',
        'size',
        'created_by',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['pricing_type' => 'unit'];

    protected $casts = [
        'pricing_type' => ServicePricingTypeEnum::class,
        'purchase_unit_factor' => 'float',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('inventory');
    }

    protected static function booted(): void
    {
        static::saving(function (ProductMaster $master): void {
            if ($master->variant_of_id !== null && ($master->isDirty(['color', 'size', 'variant_of_id']) || ! $master->exists)) {
                $master->name = $master->variantName();
            }
            $master->name_key = ArabicName::normalize($master->name);
            $master->sku = filled($master->sku) ? strtoupper(trim($master->sku)) : null;
        });

        // رمزٌ واحد للمنتج في كل الفروع: يُولَّد مرة للبطاقة إن لم يُدخل.
        static::created(function (ProductMaster $master): void {
            if ($master->sku === null) {
                $master->sku = $master->variant_of_id !== null
                    ? $master->variantOf->sku.'-'.$master->id
                    : 'P-'.str_pad((string) $master->id, 6, '0', STR_PAD_LEFT);
                $master->saveQuietly();
            }
        });

        static::saved(function (ProductMaster $master): void {
            if (! $master->wasRecentlyCreated && $master->wasChanged(self::SHARED)) {
                $master->pushToBranches();
            }

            if ($master->wasChanged([...self::INHERITED, 'name'])) {
                $master->variants->each(fn (ProductMaster $variant) => $variant->update([
                    ...$master->only(self::INHERITED),
                    'name' => $variant->variantName($master),
                ]));
            }
        });
    }

    /** يكتب الحقول المشتركة على صفوف كل الفروع — بأحداثها، فتتبعها خدمة المنتج المباع كخدمة. */
    /** صفوف فروع البطاقة كما يراها $user — مدير الفرع لا يرى أسعار الفروع الأخرى ولا أرصدتها. */
    public static function branchRowsFor(User $user): Closure
    {
        return fn ($q) => $q->with('branch:id,name')
            ->when(! $user->roleName?->isSuperAdmin(), fn ($q) => $q->where('branch_id', $user->branchId))
            ->orderBy('branch_id');
    }

    public function pushToBranches(): void
    {
        Product::fromMaster(fn () => $this->products()->withTrashed()->get()
            ->each(fn (Product $product) => $product->fill($this->only(self::SHARED))->save()));
    }

    /** «تيشيرت — أحمر — L» */
    public function variantName(?ProductMaster $parent = null): string
    {
        $parent ??= $this->variantOf;

        return implode(' — ', array_filter([$parent?->name, $this->color, $this->size], fn ($part) => filled($part)));
    }

    /**
     * بطاقة صفٍّ جديد في `products`: بالرمز إن وُجد، وإلا بالاسم المطبَّع (منع
     * التكرار)، وإلا بطاقةٌ جديدة من بيانات الصف نفسه.
     */
    public static function resolveFor(Product $product): self
    {
        $sku = filled($product->sku) ? strtoupper(trim($product->sku)) : null;

        $existing = $sku !== null
            ? static::query()->where('sku', $sku)->first()
            : static::query()->where('name_key', ArabicName::normalize($product->name))->first();

        return $existing ?? static::create([
            ...$product->only(self::SHARED),
            'sku' => $sku,
            'created_by' => auth()->id(),
        ]);
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('images');
    }

    /** @return HasMany<Product, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /** @return BelongsTo<ProductMaster, $this> */
    public function variantOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'variant_of_id');
    }

    /** @return HasMany<ProductMaster, $this> */
    public function variants(): HasMany
    {
        return $this->hasMany(self::class, 'variant_of_id');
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

    /** @return BelongsTo<ProductUnit, $this> */
    public function purchaseUnit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class, 'purchase_unit_id');
    }

    /**
     * @param  Builder<$this>  $query
     * @param  array<string, mixed>  $filters
     */
    public function scopeFilteredBy(Builder $query, array $filters): void
    {
        $search = $filters['search'] ?? null;

        $query
            ->when(filled($search), fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', '%'.$search.'%')
                ->orWhere('sku', 'like', '%'.$search.'%')
                ->orWhere('barcode', 'like', '%'.$search.'%')
                // الأب يظهر إن طابق أحدُ متغيّراته.
                ->orWhereHas('variants', fn ($q) => $q->where('sku', 'like', '%'.$search.'%')->orWhere('barcode', 'like', '%'.$search.'%'))))
            ->when(filled($filters['category_id'] ?? null), fn ($q) => $q->where('category_id', (int) $filters['category_id']));
    }
}
