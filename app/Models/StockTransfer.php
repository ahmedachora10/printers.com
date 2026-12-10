<?php

namespace App\Models;

use App\Enums\StockTransferStatusEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * نقل مخزون بين فرعين — سجلّه الكامل في أعمدته: من طلب ومتى، من سلّم ومتى،
 * من استلم ومتى، والكميات في كل مرحلة على سطوره.
 */
class StockTransfer extends Model
{
    use LogsActivity;

    protected $fillable = [
        'transfer_number',
        'from_branch_id',
        'to_branch_id',
        'status',
        'notes',
        'requested_by',
        'shipped_by',
        'shipped_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'received_by',
        'received_at',
        'cancelled_at',
    ];

    protected $casts = [
        'status' => StockTransferStatusEnum::class,
        'shipped_at' => 'datetime',
        'rejected_at' => 'datetime',
        'received_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['status', 'rejection_reason'])->logOnlyDirty()->useLogName('inventory');
    }

    /** @return BelongsTo<Branch, $this> */
    public function fromBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'from_branch_id');
    }

    /** @return BelongsTo<Branch, $this> */
    public function toBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'to_branch_id');
    }

    /** @return HasMany<StockTransferLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(StockTransferLine::class);
    }

    /** @return BelongsTo<User, $this> */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function shippedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shipped_by');
    }

    /** @return BelongsTo<User, $this> */
    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    /** @return BelongsTo<User, $this> */
    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /**
     * مدير النظام يرى كل النقل؛ غيره ما كان فرعه طرفاً فيه — مرسلاً أو مستلماً.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->roleName?->isSuperAdmin()) {
            return;
        }

        $query->where(fn ($q) => $q->where('from_branch_id', $user->branchId)->orWhere('to_branch_id', $user->branchId));
    }
}
