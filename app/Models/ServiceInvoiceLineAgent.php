<?php

namespace App\Models;

use App\Enums\LineAgentCommissionTypeEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Task 251 — a commission owner on a service line, with a snapshot of their terms and amount. A
 * line has more than one, each on the line's own base independently of the others. The amounts are
 * summed per agent in service_invoice_agent.line_commission_amount, from which they fall due and
 * are paid.
 */
class ServiceInvoiceLineAgent extends Model
{
    protected $fillable = [
        'service_invoice_line_id',
        'agent_id',
        'commission_type',
        'commission_value',
        'commission_amount',
    ];

    protected $casts = [
        'commission_type' => LineAgentCommissionTypeEnum::class,
        'commission_value' => 'decimal:2',
        'commission_amount' => 'decimal:2',
    ];

    /** @return BelongsTo<Agent, $this> */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'agent_id');
    }

    /**
     * The sum of the agents' commissions per line — joined to service_invoice_lines with
     * leftJoinSub.
     */
    public static function totalsPerLine(): Builder
    {
        return DB::table('service_invoice_line_agents')
            ->groupBy('service_invoice_line_id')
            ->select('service_invoice_line_id', DB::raw('SUM(commission_amount) as amount'));
    }
}
