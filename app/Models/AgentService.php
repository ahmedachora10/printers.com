<?php

namespace App\Models;

use App\Enums\LineAgentCommissionTypeEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * Task 153: the agent's set commission for a branch service. The row imposes its type and value on
 * the employee in the POS (`CalculateServiceInvoiceAction`); no row = the employee types it.
 */
class AgentService extends Model
{
    protected $fillable = [
        'agent_id',
        'branch_service_id',
        'commission_type',
        'commission_value',
    ];

    protected $casts = [
        'commission_type' => LineAgentCommissionTypeEnum::class,
        'commission_value' => 'decimal:2',
    ];

    /** @return BelongsTo<Agent, $this> */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    /**
     * The agents' set commissions for the page's services, grouped by service for the edit dialog.
     *
     * @param  iterable<int>  $branchServiceIds
     * @return Collection<int|string, Collection<int, array{agentId: int, type: string, value: float}>>
     */
    public static function groupedByService(iterable $branchServiceIds): Collection
    {
        return self::query()
            ->whereIn('branch_service_id', $branchServiceIds)
            ->get()
            ->groupBy('branch_service_id')
            ->map(fn ($rows) => $rows->map(fn (self $r) => [
                'agentId' => $r->agent_id,
                'type' => $r->commission_type->value,
                'value' => (float) $r->commission_value,
            ])->values())
            ->toBase();
    }
}
