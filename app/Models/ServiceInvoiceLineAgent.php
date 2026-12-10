<?php

namespace App\Models;

use App\Enums\LineAgentCommissionTypeEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * تاسك 251 — صاحب عمولةٍ على سطر خدمة، بلقطة شروطه ومبلغه. للسطر أكثر من واحد،
 * كلٌّ على أساس السطر نفسه مستقلاً عن غيره. المبالغ تُجمع لكل مندوب في
 * service_invoice_agent.line_commission_amount، ومنه تُستحق وتُصرف.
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

    /** مجموع عمولات المناديب لكل سطر — يُضمّ إلى service_invoice_lines بـ leftJoinSub. */
    public static function totalsPerLine(): Builder
    {
        return DB::table('service_invoice_line_agents')
            ->groupBy('service_invoice_line_id')
            ->select('service_invoice_line_id', DB::raw('SUM(commission_amount) as amount'));
    }
}
