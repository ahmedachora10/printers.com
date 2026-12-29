<?php

namespace App\Models;

use Database\Factories\BranchFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class Branch extends Model implements HasMedia
{
    /** @use HasFactory<BranchFactory> */
    use HasFactory, InteractsWithMedia, LogsActivity, SoftDeletes;

    protected $fillable = [
        'name',
        'city_id',
        'owner_id',
        'phone',
        'address',
        'business_type',
        'commercial_reg_no',
        'tax_number',
        'vat_rate_override',
        'subscription_starts_at',
        'subscription_ends_at',
        'subscription_grace_until',
        'is_active',
    ];

    protected $casts = [
        'vat_rate_override' => 'decimal:2',
        'subscription_starts_at' => 'date',
        'subscription_ends_at' => 'date',
        'subscription_grace_until' => 'date',
        'is_active' => 'boolean',
    ];

    protected static $recordEvents = ['updated'];

    /**
     * Task 228: the renewal and freeze log is the activity log — no dedicated table, and updates
     * only (creating a branch is not a renewal). The other columns are logged by
     * UpdateBranchProfileAction by hand.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['subscription_starts_at', 'subscription_ends_at', 'subscription_grace_until', 'is_active'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('branches');
    }

    /**
     * Task 228: the days from today to the end of the subscription — computed on every request, so
     * the counter "updates daily" with no column and no command. Negative after expiry, null with
     * no subscription set.
     */
    public function subscriptionDaysLeft(): ?int
    {
        return $this->subscription_ends_at
            ? (int) today()->diffInDays($this->subscription_ends_at, false)
            : null;
    }

    /**
     * Task 228: the single source of the subscription status — read by the middleware, the UI and
     * the alert. The end day itself is still within the subscription, and so is the last day of the
     * grace period.
     *
     * @return 'active'|'expiring'|'grace'|'expired'|null
     */
    public function subscriptionState(): ?string
    {
        $days = $this->subscriptionDaysLeft();

        return match (true) {
            $days === null => null,
            $days > 30 => 'active',
            $days >= 0 => 'expiring',
            $this->subscription_grace_until?->gte(today()) === true => 'grace',
            default => 'expired',
        };
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('logo')->singleFile();
    }

    /**
     * The branch logo's path, kept for the request's lifetime by branch id.
     *
     * The logo is read twice on the invoice page: once in the system header from the user's branch,
     * and once on the document from the invoice's branch — two different instances of the same row,
     * so each used to query `media` separately. It is kept in the container, not in a static
     * variable: Laravel flushes it between requests and between queue jobs, so no old logo survives
     * uploading a new one.
     */
    public function logoUrl(): ?string
    {
        $key = 'branch_logo_url_'.$this->getKey();

        app()->scopedIf($key, fn () => $this->getFirstMediaUrl('logo') ?: null);

        return app()->make($key);
    }

    /**
     * The header of every printed sheet (Task 36): the company data as BranchIdentity shows it —
     * and Task 122 added the commercial register. A deleted branch prints without data rather than
     * with an error.
     *
     * @return array{name: ?string, phone: ?string, address: ?string, commercialRegNo: ?string, taxNumber: ?string, logoUrl: ?string}
     */
    public static function printIdentity(?self $branch): array
    {
        return [
            'name' => $branch?->name,
            'phone' => $branch?->phone,
            'address' => $branch?->address,
            'commercialRegNo' => $branch?->commercial_reg_no,
            'taxNumber' => $branch?->tax_number,
            'logoUrl' => $branch?->logoUrl(),
        ];
    }

    /** @return BelongsTo<City, $this> */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return HasMany<User, $this> */
    public function employees(): HasMany
    {
        return $this->hasMany(User::class, 'branch_id');
    }

    /** @return BelongsToMany<ServiceTemplate, $this, BranchService, 'pivot'> */
    public function serviceTemplates(): BelongsToMany
    {
        return $this->belongsToMany(ServiceTemplate::class, 'branch_services')
            ->using(BranchService::class)
            ->withPivot(['id', 'base_commission_pct', 'max_discount_pct', 'max_selling_price', 'pricing_type', 'price_per_sqm', 'agent_commission_per_sqm', 'note_examples', 'has_materials', 'materials_cost', 'is_active'])
            ->withTimestamps();
    }

    /**
     * Task 309: the branches this one may transfer to and from. Kept in both directions — written
     * by syncLinks() alone.
     *
     * @return BelongsToMany<self, $this>
     */
    public function linkedBranches(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'branch_links', 'branch_id', 'linked_branch_id');
    }

    /** @param list<int> $ids */
    public function syncLinks(array $ids): void
    {
        $this->linkedBranches()->sync($ids);
        $this->belongsToMany(self::class, 'branch_links', 'linked_branch_id', 'branch_id')->sync($ids);
    }

    /**
     * Every link at once, for screens listing products of several branches.
     *
     * @return \Illuminate\Support\Collection<int, list<int>> branchId ⇒ the ids linked to it
     */
    public static function links(): \Illuminate\Support\Collection
    {
        return DB::table('branch_links')->get()
            ->groupBy('branch_id')
            ->map(fn ($rows) => $rows->map(fn ($row) => (int) $row->linked_branch_id)->all());
    }

    /** @return Collection<int, PaymentMethod> */
    public function enabledPaymentMethods(): Collection
    {
        $ids = json_decode(Setting::get('enabled_payment_methods', $this->id, '[]'), true) ?? [];

        // Task 59: the branch sees only the general methods and those it added — not another
        // branch's.
        $query = PaymentMethod::where('is_active', true)->visibleToBranch($this->id);

        if (! empty($ids)) {
            $query->whereIn('id', $ids);
        }

        return $query->orderBy('name')->get();
    }

    public function scopeActive($query)
    {
        $query->where('is_active', true);
    }

    public function scopeHasManager($query)
    {
        $query->whereNotNull('owner_id');
    }
}
