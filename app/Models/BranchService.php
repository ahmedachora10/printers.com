<?php

namespace App\Models;

use App\Enums\ServicePricingTypeEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class BranchService extends Pivot
{
    use LogsActivity;

    /**
     * The log of selling settings, base commission and price — like the product (client answers,
     * note 5).
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('services');
    }

    protected $table = 'branch_services';

    protected $fillable = [
        'branch_id',
        'service_template_id',
        'product_id',
        'product_sale_stopped_at',
        'base_commission_pct',
        'max_discount_pct',
        'max_selling_price',
        'min_selling_price',
        'pricing_type',
        'price_per_sqm',
        'price_tiers',
        'agent_commission_per_sqm',
        'note_examples',
        'is_tahazir',
        'has_materials',
        'materials_cost',
        'deduct_materials',
        'is_active',
    ];

    protected $casts = [
        'base_commission_pct' => 'decimal:2',
        'max_discount_pct' => 'decimal:2',
        'max_selling_price' => 'decimal:2',
        'min_selling_price' => 'decimal:2',
        'pricing_type' => ServicePricingTypeEnum::class,
        'price_per_sqm' => 'decimal:2',
        'agent_commission_per_sqm' => 'decimal:2',
        'note_examples' => 'array',
        // Task 241: [{to, price, min_price, max_price}] — App\Support\PriceTiers.
        'price_tiers' => 'array',
        'is_tahazir' => 'boolean',
        'has_materials' => 'boolean',
        'materials_cost' => 'decimal:2',
        // Off = the employee earns on the whole sale, without the product's cost coming off first.
        'deduct_materials' => 'boolean',
        'is_active' => 'boolean',
    ];

    /**
     * Task 116 — a service is sellable on two conditions together: the branch row is active **and**
     * its template is active at the super admin's. Disabling the template is thus an upper breaker
     * over all branches, and each branch's status stays beneath it as it is — so re-enabling
     * returns every branch to where it was with no "previous status" table, no migration and no
     * overwritten data.
     *
     * The condition is here rather than in the disabling operation, so it applies to any service
     * added in the future.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeSellable(Builder $query): void
    {
        $query
            ->where('branch_services.is_active', true)
            ->whereRelation('serviceTemplate', 'service_templates.is_active', true);
    }

    /**
     * The branch services screen's filters — read by the screen and the export alike.
     *
     * @param  Builder<$this>  $query
     * @param  array<string, mixed>  $filters
     */
    public function scopeFilteredBy(Builder $query, array $filters): void
    {
        $query
            ->when(filled($filters['search'] ?? null), fn ($q) => $q->whereHas(
                'serviceTemplate',
                fn ($q) => $q->where('name', 'like', '%'.$filters['search'].'%'),
            ))
            ->when(filled($filters['status'] ?? null), fn ($q) => $q->where('branch_services.is_active', (bool) $filters['status']));
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<ServiceTemplate, $this> */
    public function serviceTemplate(): BelongsTo
    {
        return $this->belongsTo(ServiceTemplate::class);
    }

    /**
     * The product sold as a service — this service's price, cost and status are read from it
     * (SellProductAsServiceAction). null for an ordinary service.
     *
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    // A note for every hasMany relation here: this model is a Pivot, and `AsPivot::getForeignKey()`
    // returns the empty pivot property rather than `branch_service_id` — so the key is named
    // explicitly.

    /** @return HasMany<UserService, $this> */
    public function userCommissions(): HasMany
    {
        return $this->hasMany(UserService::class, 'branch_service_id');
    }

    /** @return HasMany<AgentService, $this> */
    public function agentCommissions(): HasMany
    {
        return $this->hasMany(AgentService::class, 'branch_service_id');
    }

    /**
     * The stock materials the service consumes (Task 50). Entirely separate from `materials_cost` —
     * that is an accounting figure deducted from the employee's commission base (Task 7), while
     * these are actual movements on stock. Either may be defined without the other.
     *
     * @return HasMany<BranchServiceMaterial, $this>
     */
    public function materials(): HasMany
    {
        return $this->hasMany(BranchServiceMaterial::class, 'branch_service_id');
    }

    /**
     * Real services only — without linked products ("sell as a service" and converted ones), since
     * those are managed from the products screen (client answers, 5 December 2026).
     *
     * @param  Builder<$this>  $query
     */
    public function scopeServicesOnly(Builder $query): void
    {
        $query->whereNull('branch_services.product_id');
    }
}
