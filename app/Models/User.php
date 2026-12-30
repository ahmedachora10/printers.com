<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Casts\SanitizedHtml;
use App\Enums\AgentDiscountModeEnum;
use App\Enums\ProductPermissionEnum;
use App\Enums\Roles;
use App\Http\Requests\User\StoreUserAttachmentRequest;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Arr;
use Laratrust\Contracts\LaratrustUser;
use Laratrust\Traits\HasRolesAndPermissions;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * @property-read Roles|null $roleName
 * @property-read int|null $branchId
 * @property-read Collection<int, Role> $roles
 * @property CarbonImmutable|null $joined_date
 */
class User extends Authenticatable implements HasMedia, LaratrustUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory,
        HasRolesAndPermissions,
        InteractsWithMedia,
        Notifiable,
        SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'username',
        'name',
        'email',
        'password',
        'phone',
        'branch_id',
        'base_commission_pct',
        'referral_commission_pct',
        'joined_date',
        'notes',
        'is_active',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Task 86: the employee file's attachments — a CV, a contract, a certificate. On the private
     * disk alone: this is personal data that is not served from an open guessable link, so the
     * download goes through a policy-protected route, as transfer receipts do.
     *
     * Types are not restricted here: validation is in {@see StoreUserAttachmentRequest} with Arabic
     * messages, whereas `acceptsMimeTypes` silently refuses a valid file whose type was guessed
     * differently (docx is sometimes read as zip).
     */
    public const ATTACHMENTS_COLLECTION = 'attachments';

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::ATTACHMENTS_COLLECTION)
            ->useDisk('local');
    }

    /** Per-request memo behind {@see workBranch()} — not an attribute. */
    protected ?Branch $workBranch = null;

    protected bool $workBranchResolved = false;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'joined_date' => 'date',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'notes' => SanitizedHtml::class,
            'table_columns' => 'array',
        ];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return HasOne<Branch, $this> */
    public function branchManager(): HasOne
    {
        return $this->hasOne(Branch::class, 'owner_id');
    }

    /**
     * Task 257: the salary record by effective month, oldest first.
     *
     * @return HasMany<SalaryChange, $this>
     */
    public function salaryChanges(): HasMany
    {
        return $this->hasMany(SalaryChange::class)->orderBy('effective_from');
    }

    /**
     * The month's salary: the last change effective at its start or before, otherwise zero (before
     * hiring). From the loaded relation — whoever reads months for many employees loads it once.
     */
    public function salaryFor(CarbonImmutable $month): float
    {
        $start = $month->startOfMonth()->toDateString();

        return (float) ($this->salaryChanges->last(fn (SalaryChange $change) => $change->effective_from <= $start)?->salary ?? 0);
    }

    /** The salary in effect this month. */
    public function currentSalary(): float
    {
        return $this->salaryFor(CarbonImmutable::now());
    }

    /**
     * Records a salary effective from the first of the given month. Does nothing if it is already
     * the one in effect then; and a second change for the same month replaces its row (a
     * correction).
     */
    public function setSalary(float|int|string $salary, CarbonImmutable $from): void
    {
        $from = $from->startOfMonth();

        if (round((float) $salary, 2) === round($this->salaryFor($from), 2)) {
            return;
        }

        $this->salaryChanges()->updateOrCreate(
            ['effective_from' => $from->toDateString()],
            ['salary' => $salary],
        );
        $this->unsetRelation('salaryChanges');
    }

    /** @return HasMany<UserService, $this> */
    public function serviceCommissions(): HasMany
    {
        return $this->hasMany(UserService::class);
    }

    /** @return HasOne<AgentProfile, $this> */
    public function agentProfile(): HasOne
    {
        // Pin the foreign key: this relation is also used on the Agent subclass,
        // where the default would wrongly infer `agent_id`.
        return $this->hasOne(AgentProfile::class, 'user_id');
    }

    /**
     * The branches an agent works with, each carrying its own negotiated terms.
     * Lives here rather than on Agent so the portal — which holds a plain User
     * from the guard — can read it too.
     *
     * @return BelongsToMany<Branch, $this, AgentBranch>
     */
    public function agentBranches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'agent_branch', 'agent_id', 'branch_id')
            ->using(AgentBranch::class)
            ->withPivot(['id', 'discount_mode', 'discount_type', 'rate', 'deduct_materials'])
            ->withTimestamps();
    }

    /**
     * The terms agreed with one branch, or null when the agent is not linked to
     * it — which is exactly what makes the agent unavailable in that branch.
     * Reads an already-loaded relation when there is one, so callers that eager
     * load a whole POS list do not fire a query per agent.
     */
    public function termsForBranch(int $branchId): ?AgentBranch
    {
        $branch = $this->relationLoaded('agentBranches')
            ? $this->agentBranches->firstWhere('id', $branchId)
            : $this->agentBranches()->where('branches.id', $branchId)->first();

        return $branch?->pivot;
    }

    /**
     * The agent's branches whose commissions $actor manages: all of them for the super admin, and
     * only their own branch for a branch manager.
     *
     * @return list<int>
     */
    public function agentBranchIdsManagedBy(User $actor): array
    {
        $ids = $this->agentBranches()->pluck('branches.id');

        return ($actor->roleName?->isSuperAdmin() ? $ids : $ids->intersect([$actor->branchId]))
            ->values()->all();
    }

    /** @return Attribute<Roles|null, never> */
    public function roleName(): Attribute
    {
        return Attribute::make(
            // Laratrust reads the roles once and keeps them on the user instance, so reading the
            // role from it saves a second query for the same row — and changing the role flushes
            // its cache, so no old role lingers. "Agent" is an extra role added on top of the
            // employee's role, so the main role is the other one whenever there is one; only a pure
            // agent returns AGENT. Being an agent is read with isAgent().
            get: function () {
                $roles = $this->getRoles();

                return Roles::tryFrom(Arr::first($roles, fn ($r) => $r !== Roles::AGENT->value) ?? $roles[0] ?? '');
            },
        );
    }

    /**
     * Task 312: a products manager — and, when named, holding the permission the super admin grants
     * for that area.
     */
    public function managesProducts(?ProductPermissionEnum $permission = null): bool
    {
        return $this->roleName?->isProductsManager() === true
            && ($permission === null || $this->hasPermission($permission->value));
    }

    /** Cost and profit are hidden from a products manager alone, unless granted. */
    public function seesProductCosts(): bool
    {
        return ! $this->managesProducts() || $this->managesProducts(ProductPermissionEnum::COSTS);
    }

    /** Holds the agent role — alone, or on top of a staff role. */
    public function isAgent(): bool
    {
        return $this->hasRole(Roles::AGENT->value);
    }

    /**
     * "Also an agent" on the user page grants the role only, while the invoice's agent list
     * requires a link in agent_branch — so we link them to their branch with zero terms if they are
     * not linked to any branch, and the terms are set later from the agents page. An existing link
     * is not touched.
     */
    public function ensureAgentBranch(): void
    {
        if ($this->branch_id && ! $this->agentBranches()->exists()) {
            $this->agentBranches()->attach($this->branch_id, ['discount_mode' => AgentDiscountModeEnum::Discount->value]);
        }
    }

    /**
     * Why this user may not hold a session, or null when they may. Read by the
     * login request and EnsureUserIsActive (task 15). Task 228 adds the branch:
     * a frozen branch (`branches.is_active` off) locks out all of its users.
     * Agents span several branches, so their home branch does not lock them.
     * Staff with no branch at all are locked out until they are given one.
     */
    public function accessDeniedReason(): ?string
    {
        if (! $this->is_active) {
            return 'هذا الحساب معطّل، راجع الإدارة';
        }

        if (! $this->roleName?->isAgent() && $this->workBranch()?->is_active === false) {
            return 'هذا الفرع مجمَّد، راجع الإدارة';
        }

        // Lists read a null branch as "every branch", so staff without one must not get in.
        if ($this->roleName !== null && ! $this->roleName->isSuperAdmin() && ! $this->roleName->isAgent() && $this->branchId === null) {
            return 'حسابك غير مرتبط بفرع، راجع الإدارة';
        }

        return null;
    }

    /**
     * The branch this user works out of, resolved once and kept on the instance
     * for the rest of the request. The shared Inertia layout and whatever the
     * page itself needs from the branch then cost a single query between them
     * instead of one each.
     *
     * A branch-admin is resolved through `branches.owner_id`; that row is
     * already loaded by the `branchId` accessor, so reusing it here is free.
     */
    public function workBranch(): ?Branch
    {
        if ($this->workBranchResolved) {
            return $this->workBranch;
        }

        $this->workBranchResolved = true;

        if ($this->roleName?->isBranchAdmin()) {
            return $this->workBranch = $this->branchManager;
        }

        $branchId = $this->attributes['branch_id'] ?? null;

        return $this->workBranch = $branchId
            ? Branch::find($branchId)
            : null;
    }

    /** @return Attribute<int|null, never> */
    public function branchId(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->roleName?->isBranchAdmin()
                ? $this->branchManager?->id
                // Read the raw column directly: this accessor is registered for the
                // `branch_id` key, so `$this->branch_id` would recurse into it.
                : ($this->attributes['branch_id'] ?? null),
        );
    }

    /**
     * Who can have raised an invoice, for a report's "employee" filter: the active users of the
     * branch or branches (all branches when empty). Agents never create invoices.
     *
     * @return \Illuminate\Support\Collection<int, array{id: int, name: string}>
     */
    public static function invoiceRaiserOptions(int|array|null $branchId): \Illuminate\Support\Collection
    {
        return static::query()
            ->where('is_active', true)
            ->when($branchId, fn ($q) => $q->whereIn('branch_id', (array) $branchId))
            // Pure agents only: a staff member who is also an agent still raises invoices.
            ->whereHas('roles', fn ($q) => $q->where('name', '!=', Roles::AGENT->value))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (self $u) => ['id' => (int) $u->id, 'name' => (string) $u->name]);
    }
}
