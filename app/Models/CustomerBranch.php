<?php

namespace App\Models;

use App\Enums\CustomerTierEnum;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * The customer's account in one branch. The customer themselves (their identity) is one for all
 * branches, and what is specific to each branch is here: their points, tier, spend, credit limit,
 * agent, notes and active state. No branch sees another branch's account.
 */
class CustomerBranch extends Pivot
{
    use LogsActivity;

    public const FIELDS = ['points_balance', 'cumulative_spend', 'tier', 'credit_limit', 'agent_id', 'notes', 'is_active'];

    protected $table = 'customer_branch';

    public $incrementing = true;

    protected $attributes = [
        'points_balance' => 0,
        'cumulative_spend' => 0,
        'tier' => 'none',
        'is_active' => true,
    ];

    protected $casts = [
        'tier' => CustomerTierEnum::class,
        'credit_limit' => 'decimal:2',
        'cumulative_spend' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        // Dirty-only: loyalty earns touch points/spend on every paid invoice —
        // logging full snapshots each time would drown the CRM timeline.
        return LogOptions::defaults()
            ->logOnly(self::FIELDS)
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('customers');
    }

    /**
     * The customer's account in the branch, locked for writing — every points movement goes through
     * it.
     */
    public static function lockFor(int $customerId, int $branchId): ?self
    {
        return self::query()
            ->where('customer_id', $customerId)
            ->where('branch_id', $branchId)
            ->lockForUpdate()
            ->first();
    }

    /**
     * A loyalty movement on this account, with its balance after updating.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function record(array $attributes): LoyaltyTransaction
    {
        return LoyaltyTransaction::create([
            ...$attributes,
            'customer_id' => $this->customer_id,
            'branch_id' => $this->branch_id,
            'balance_after' => (int) $this->points_balance,
        ]);
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<User, $this> */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_id');
    }
}
