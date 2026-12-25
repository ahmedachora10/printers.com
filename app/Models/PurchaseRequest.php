<?php

namespace App\Models;

use App\Enums\PurchaseRequestStatusEnum;
use Database\Factories\PurchaseRequestFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * An internal purchase request raised by an employee or accountant, approved
 * or rejected by the branch admin, and optionally turned into an M29
 * purchase order afterwards.
 */
class PurchaseRequest extends Model
{
    /** @use HasFactory<PurchaseRequestFactory> */
    use HasFactory, LogsActivity, SoftDeletes;

    protected $fillable = [
        'branch_id',
        'requested_by',
        'status',
        'notes',
        'decided_by',
        'decided_at',
        'decision_reason',
        'stock_fed_at',
        'purchase_order_id',
    ];

    protected $casts = [
        'status' => PurchaseRequestStatusEnum::class,
        'decided_at' => 'datetime',
        'stock_fed_at' => 'datetime',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->useLogName('inventory');
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<User, $this> */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** @return BelongsTo<PurchaseOrder, $this> */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /** @return HasMany<PurchaseRequestLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseRequestLine::class, 'request_id');
    }

    /**
     * The stock movements born from approving this request (Task 68). `reference_id` is an id
     * within its table, not across tables, so the type is a necessary condition rather than an
     * optimization.
     *
     * @return HasMany<StockMovement, $this>
     */
    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class, 'reference_id')
            ->where('reference_type', self::class)
            ->oldest('id');
    }

    /**
     * Task 68: a request whose approval already fed the stock never walks the purchase-order path
     * as well — the same quantity would land in the insert-only ledger twice, and no row there can
     * be taken back. Requests approved before that change carry no seal, so they still convert.
     */
    public function canConvert(): bool
    {
        return $this->status->canConvert() && $this->stock_fed_at === null;
    }

    /**
     * Estimated total of the request (lines with no estimate count as zero). Task 89: the approved
     * value takes precedence over the requested one once the decision is made — what is actually
     * paid is what the approver settled on, not what the requester estimated.
     */
    public function estimatedTotal(): float
    {
        return (float) $this->lines
            ->map(fn (PurchaseRequestLine $line) => $line->effectiveQty() * ($line->effectiveUnitCost() ?? 0))
            ->sum();
    }

    /**
     * Narrows the query to what the given user is allowed to see, mirroring
     * PurchaseRequestPolicy::view: super-admin sees everything, a branch admin or accountant their
     * own branch (Task 108), and an employee only their own requests.
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->roleName?->isSuperAdmin()) {
            return $query;
        }

        if ($user->roleName?->isBranchAdmin() || $user->roleName?->isAccountant()) {
            return $query->where('branch_id', $user->branchId);
        }

        return $query->where('requested_by', $user->id);
    }
}
