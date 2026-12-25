<?php

namespace App\Models;

use App\Enums\ServicePricingTypeEnum;
use App\Support\ArabicName;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * The product's master card — shared between branches, edited by the super admin. Each linked
 * branch has a row in `products` on which the shared fields ({@see SHARED}) are written at every
 * save, so every reader of `products` stays as it is.
 */
class ProductMaster extends Model implements HasMedia
{
    use InteractsWithMedia, LogsActivity, SoftDeletes;

    /**
     * What is copied from the card to each branch's row — the rest (price, minimum, active state,
     * cost) belongs to the branch.
     */
    public const SHARED = ['name', 'sku', 'barcode', 'category_id', 'unit_id', 'pricing_type', 'purchase_unit_id', 'purchase_unit_factor'];

    /** What a variant inherits from its parent at every edit. */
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

        // One SKU for the product in all branches: generated once for the card if not entered.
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

    /**
     * Writes the shared fields on every branch's row — with their events, so the service of a
     * product sold as a service follows.
     */
    public function pushToBranches(): void
    {
        Product::fromMaster(fn () => $this->products()->withTrashed()->get()
            ->each(fn (Product $product) => $product->fill($this->only(self::SHARED))->save()));
    }

    /** "T-shirt — Red — L" */
    public function variantName(?ProductMaster $parent = null): string
    {
        $parent ??= $this->variantOf;

        return implode(' — ', array_filter([$parent?->name, $this->color, $this->size], fn ($part) => filled($part)));
    }

    /**
     * The card of a new row in `products`: by SKU if any, otherwise by the normalized name
     * (preventing duplicates), otherwise a new card from the row's own data.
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

    /**
     * Task 291: each invoice line's product picture for the print sheet, in line order — null for a
     * line without a product or a card without a picture. Works on a quotation's unsaved lines too.
     *
     * @param  Collection<int, ProductInvoiceLine|ServiceInvoiceLine>  $lines
     * @return list<string|null>
     */
    public static function lineImages(Collection $lines): array
    {
        $isService = $lines->first() instanceof ServiceInvoiceLine;
        $lines->loadMissing(($isService ? 'branchService.' : '').'product.master.media');

        return $lines->map(function ($line) use ($isService) {
            $product = $isService ? $line->branchService?->product : $line->product;

            return $product?->master?->getFirstMediaUrl('images') ?: null;
        })->values()->all();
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
                // The parent shows if one of its variants matches.
                ->orWhereHas('variants', fn ($q) => $q->where('sku', 'like', '%'.$search.'%')->orWhere('barcode', 'like', '%'.$search.'%'))))
            ->when(filled($filters['category_id'] ?? null), fn ($q) => $q->where('category_id', (int) $filters['category_id']));
    }
}
