<?php

namespace App\Models;

use App\Enums\CustomerTierEnum;
use App\Enums\CustomerTypeEnum;
use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Customer extends Model
{
    /** @use HasFactory<CustomerFactory> */
    use HasFactory;

    use LogsActivity;
    use SoftDeletes;

    /**
     * The customer's identity — one for all branches. What is specific to each branch (points,
     * tier, spend, credit, agent, notes, active state) is in their account there: CustomerBranch.
     */
    public const IDENTITY_FIELDS = ['full_name', 'phone', 'email', 'customer_type', 'company_name', 'tax_number'];

    public const WALK_IN_NAME = 'عميل عابر';

    protected $fillable = self::IDENTITY_FIELDS;

    protected $casts = [
        'customer_type' => CustomerTypeEnum::class,
    ];

    /**
     * The customer by mobile number; a deleted one comes back by being registered again (the number
     * is unique even when deleted).
     */
    public static function forPhone(string $phone): self
    {
        $customer = self::withTrashed()->firstOrNew(['phone' => $phone]);
        $customer->deleted_at = null;

        return $customer;
    }

    /**
     * Fills the identity from what was typed: a new customer takes all of it, and a registered one
     * is not written over — only blanks and the walk-in customer name are filled.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function fillIdentity(array $attributes): static
    {
        foreach (Arr::only($attributes, self::IDENTITY_FIELDS) as $key => $value) {
            $current = $this->exists ? $this->getAttribute($key) : null;

            if (filled($value) && ($current === null || $current === self::WALK_IN_NAME)) {
                $this->setAttribute($key, $value);
            }
        }

        return $this;
    }

    /**
     * The invoice's customer from a typed name/mobile: the customer with that number, otherwise a
     * new customer, linked to the invoice's branch.
     */
    public static function resolveWalkIn(int $branchId, string $name, ?string $phone, ?string $taxNumber = null): self
    {
        $customer = $phone === null ? new self : self::forPhone($phone);

        $customer->fillIdentity([
            'full_name' => $name !== '' ? $name : self::WALK_IN_NAME,
            'phone' => $phone,
            'tax_number' => $taxNumber,
            'customer_type' => CustomerTypeEnum::Individual,
        ])->save();

        $customer->attachTo($branchId);

        return $customer;
    }

    /**
     * The mobile number may not belong to another customer (a deleted one counts in the unique
     * index).
     */
    public static function uniquePhoneRule(self $customer): Unique
    {
        return Rule::unique('customers', 'phone')->ignore($customer->id);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('customers');
    }

    /** @return HasMany<CustomerBranch, $this> */
    public function accounts(): HasMany
    {
        return $this->hasMany(CustomerBranch::class);
    }

    /**
     * Their account in the branch, or null if they are not one of its customers. Reads the loaded
     * relation if present, so the POS lists fire no query per customer.
     */
    public function accountFor(?int $branchId): ?CustomerBranch
    {
        return $this->relationLoaded('accounts')
            ? $this->accounts->firstWhere('branch_id', $branchId)
            : $this->accounts()->where('branch_id', $branchId)->first();
    }

    /**
     * Links them to the branch (their first invoice there, or being added from the customers
     * screen) and returns their account.
     *
     * @param  array<string, mixed>  $values
     */
    public function attachTo(int $branchId, array $values = []): CustomerBranch
    {
        $account = $this->accounts()->firstOrCreate(['branch_id' => $branchId], $values);

        if ($this->relationLoaded('accounts') && $account->wasRecentlyCreated) {
            $this->accounts->push($account);
        }

        return $account;
    }

    /**
     * What the screens show of their loaded accounts: the user's branch account as is, and for the
     * super admin the aggregate of their branches — points and spend are summed, the tier is the
     * highest, active if active in any branch, and credit, agent and notes when there is a single
     * branch.
     *
     * @return array{points_balance: int, cumulative_spend: float, tier: CustomerTierEnum, is_active: bool, credit_limit: ?string, agent_id: ?int, notes: ?string, account: ?CustomerBranch}
     */
    public function accountsSummary(): array
    {
        $accounts = $this->accounts;
        $single = $accounts->count() === 1 ? $accounts->first() : null;

        return [
            'points_balance' => (int) $accounts->sum('points_balance'),
            'cumulative_spend' => round((float) $accounts->sum('cumulative_spend'), 2),
            'tier' => $accounts->pluck('tier')->sortByDesc(fn (CustomerTierEnum $tier) => $tier->rank())->first() ?? CustomerTierEnum::None,
            'is_active' => $accounts->contains('is_active', true),
            'credit_limit' => $single?->credit_limit,
            'agent_id' => $single?->agent_id,
            'notes' => $single?->notes,
            'account' => $single,
        ];
    }

    /**
     * The branch's customers.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeInBranch(Builder $query, ?int $branchId): void
    {
        $query->whereHas('accounts', fn ($q) => $q->where('branch_id', $branchId));
    }

    /**
     * Shape this customer for the POS customer picker, including loyalty eligibility. Shared by the
     * POS create screens and the async customer-search endpoint.
     *
     * @param  int  $reservedPoints  the points reserved on their not-yet-approved invoices (ResolveAvailablePointsAction): shown and subtracted from what is available, so what the cashier sees is what can actually be redeemed.
     * @return array<string, mixed>
     */
    public function toPosArray(?int $branchId, ?LoyaltyConfig $loyalty, bool $loyaltyActive, int $reservedPoints = 0): array
    {
        // Their account in the POS branch. One not linked to the branch yet (found by full mobile
        // number) is shown without points or a tier, and the invoice links them when saved.
        $account = $this->accountFor($branchId);
        $tier = $account?->tier ?? CustomerTierEnum::None;
        $points = (int) $account?->points_balance;

        $eligible = $loyaltyActive
            && $this->customer_type === CustomerTypeEnum::Individual
            && $account?->agent_id === null;

        return [
            'id' => $this->id,
            'linked' => $account !== null,
            'fullName' => $this->full_name,
            'phone' => $this->phone,
            'taxNumber' => $this->tax_number,
            'agentId' => $account?->agent_id,
            'pointsBalance' => $points,
            'reservedPoints' => $reservedPoints,
            'availablePoints' => max(0, $points - $reservedPoints),
            'tier' => $tier->value,
            'tierLabel' => $tier->label(),
            'tierDiscountPct' => $eligible ? $loyalty->discountPctForTier($tier) : 0.0,
            'loyaltyEligible' => $eligible,
            // Task 93: the address book travels with the customer card, so choosing them in the POS
            // costs no query. Read from the loaded relation alone — without eager loading it comes
            // back empty and fires no query per customer in the list.
            'addresses' => $this->relationLoaded('addresses')
                ? $this->addresses->where('branch_id', $branchId)->map(fn (CustomerAddress $address) => [
                    'id' => $address->id,
                    'label' => $address->label,
                    'address' => $address->address,
                    'locationUrl' => $address->location_url,
                    'displayLabel' => $address->displayLabel(),
                    'deliveryZoneId' => $address->delivery_zone_id,
                    'isDefault' => $address->is_default,
                ])->values()->all()
                : [],
        ];
    }

    /**
     * The customer's address book (Task 93) — the default first, so the POS selects it without
     * searching.
     *
     * @return HasMany<CustomerAddress, $this>
     */
    public function addresses(): HasMany
    {
        return $this->hasMany(CustomerAddress::class)
            ->orderByDesc('is_default')
            ->orderBy('id');
    }

    /** @return HasMany<ProductInvoice, $this> */
    public function productInvoices(): HasMany
    {
        return $this->hasMany(ProductInvoice::class, 'customer_id');
    }

    /** @return HasMany<ServiceInvoice, $this> */
    public function serviceInvoices(): HasMany
    {
        return $this->hasMany(ServiceInvoice::class, 'customer_id');
    }

    /** @return HasMany<LoyaltyTransaction, $this> */
    public function loyaltyTransactions(): HasMany
    {
        return $this->hasMany(LoyaltyTransaction::class);
    }

    /** Arabic and Persian digits ← latin, everything else as is. */
    public static function latinDigits(string $text): string
    {
        return str_replace(mb_str_split('٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹'), [...range(0, 9), ...range(0, 9)], $text);
    }

    /**
     * The unified mobile format, without spaces: Saudi 05XXXXXXXX, and international +country code
     * (+923029216123). Arabic digits become latin, and everything that is not a digit is removed
     * (spaces, dashes, direction marks in pasted text) except a leading +, and a leading 00 becomes
     * +. What still does not match afterwards is refused by validation (PhoneNumber).
     */
    public static function normalizePhone(?string $phone): ?string
    {
        $phone = preg_replace('/[^\d+]/', '', self::latinDigits((string) $phone));
        $international = str_starts_with($phone, '+') || str_starts_with($phone, '00');
        $digits = preg_replace('/^00/', '', preg_replace('/\D/', '', $phone));

        if ($digits === '') {
            return null;
        }

        // A Saudi mobile in any format (+966 / 00966 / 966 / without the zero) ← 05XXXXXXXX.
        $digits = preg_replace('/^966(?=5)/', '0', $digits);

        if (preg_match('/^5\d{8}$/', $digits)) {
            return '0'.$digits;
        }

        return $international && ! str_starts_with($digits, '0') ? '+'.$digits : $digits;
    }

    /** Search text without letters is read as a mobile number in its unified format. */
    public static function phoneFromTerm(string $term): ?string
    {
        return preg_match('/\p{L}/u', $term) ? null : self::normalizePhone($term);
    }

    /**
     * Search by name or mobile. Text without letters is read as a mobile number in its unified
     * format, so "+966 55 172" finds 0551728069.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeMatching(Builder $query, string $term): void
    {
        $term = trim($term);
        $phone = self::phoneFromTerm($term);

        $phone !== null ? $query->where('phone', 'like', "%{$phone}%") : $query->where('full_name', 'like', "%{$term}%");
    }

    /**
     * The customers screen's filters — read by the screen and the export alike. The branch filter
     * is not here: it is a permission scope the controller settles before any filter.
     *
     * @param  Builder<$this>  $query
     * @param  array<string, mixed>  $filters
     */
    public function scopeFilteredBy(Builder $query, array $filters, ?int $branchId = null): void
    {
        $search = $filters['search'] ?? null;
        // Tier and agent come from their account in the chosen branch (or any branch for a super
        // admin with none chosen).
        $account = fn (string $column, mixed $value) => fn ($q) => $q->whereHas('accounts', fn ($a) => $a
            ->when($branchId, fn ($a) => $a->where('branch_id', $branchId))
            ->where($column, $value));

        $query
            ->when(filled($search), fn ($q) => $q->matching($search))
            ->when(filled($filters['tier'] ?? null), $account('tier', $filters['tier'] ?? null))
            ->when(filled($filters['type'] ?? null), fn ($q) => $q->where('customer_type', $filters['type']))
            ->when(filled($filters['agent_id'] ?? null), $account('agent_id', (int) ($filters['agent_id'] ?? 0)))
            ->when(filter_var($filters['has_outstanding'] ?? false, FILTER_VALIDATE_BOOLEAN), fn ($q) => $q->whereExists(function ($sub) use ($branchId) {
                foreach (['service_invoices', 'product_invoices'] as $table) {
                    if (Schema::hasTable($table)) {
                        $sub->selectRaw('1')->from($table)
                            ->whereColumn("{$table}.customer_id", 'customers.id')
                            ->when($branchId, fn ($s) => $s->where("{$table}.branch_id", $branchId))
                            ->where("{$table}.status", 'due')
                            ->whereNull("{$table}.deleted_at");

                        return;
                    }
                }
            }));
    }
}
