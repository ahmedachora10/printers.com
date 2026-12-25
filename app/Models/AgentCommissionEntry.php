<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Task 217 — an entry in the agent's ledger: their share of one collection step on an invoice, at
 * its date. Not edited once written except for the payout stamp (agent_payment_id); a correction is
 * a new entry (SyncAgentCommissionAction).
 *
 * What the agent is due = rebate_amount + line_commission_amount. Sales and discount are for the
 * report and the portal only.
 */
class AgentCommissionEntry extends Model
{
    /** The amount columns, in the order the sync writes them. */
    public const AMOUNTS = ['sales_amount', 'discount_amount', 'rebate_amount', 'line_commission_amount'];

    protected $fillable = [
        'agent_id',
        'branch_id',
        'invoice_type',
        'invoice_id',
        ...self::AMOUNTS,
        'earned_at',
        'agent_payment_id',
    ];

    protected $casts = [
        'earned_at' => 'datetime',
    ];

    /** @return MorphTo<Model, $this> */
    public function invoice(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return BelongsTo<User, $this> */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_id');
    }

    /**
     * One row per (agent, invoice) with the sums of its entries in $entries — read by the agent
     * commissions report and the agent portal. "Paid" = all of its due is stamped.
     *
     * @param  Builder<self>  $entries  filtered by date, branch and agent
     * @return Collection<int, self>
     */
    public static function perInvoice(Builder $entries): Collection
    {
        return $entries
            ->groupBy('agent_id', 'invoice_type', 'invoice_id')
            ->select('agent_id', 'invoice_type', 'invoice_id')
            ->selectRaw('SUM(sales_amount) as sales, SUM(discount_amount) as discount')
            ->selectRaw('SUM(rebate_amount) as rebate, SUM(line_commission_amount) as line_commission')
            ->selectRaw('SUM(CASE WHEN agent_payment_id IS NULL THEN 0 ELSE rebate_amount + line_commission_amount END) as paid')
            ->selectRaw('MAX(earned_at) as last_earned_at')
            ->with(['agent:id,name', 'invoice.user:id,name', 'invoice.branch:id,name', 'invoice.lines'])
            ->orderByDesc('last_earned_at')
            ->get();
    }

    /**
     * An (agent, invoice) row from perInvoice as shown by the report and the portal. The date is
     * the last collection in range.
     *
     * @return array<string, mixed>
     */
    public function invoiceRow(): array
    {
        $invoice = $this->invoice;
        $isService = $invoice instanceof ServiceInvoice;
        $lines = $invoice?->lines;
        $rest = ($lines?->count() ?? 0) - 1;
        $first = $lines?->first()?->{$isService ? 'service_name' : 'product_name'};

        return [
            'type' => $isService ? 'service' : 'product',
            'invoiceId' => (int) $this->invoice_id,
            'invoiceNumber' => $invoice?->invoice_number,
            'branchName' => $invoice?->branch?->name,
            'employeeName' => $invoice?->user?->name,
            // The first item, and the number of those after it.
            'itemsLabel' => $rest > 0 ? "{$first} و{$rest} أخرى" : $first,
            'invoiceTotal' => (float) ($invoice?->total_amount ?? 0),
            'discount' => round((float) $this->discount, 2),
            'rebate' => round((float) $this->rebate, 2),
            'lineCommission' => round((float) $this->line_commission, 2),
            'amount' => round((float) $this->rebate + (float) $this->line_commission, 2),
            // Task 235: what is stamped with an agent payout — the portal reads "partially
            // received" from it.
            'paidAmount' => round((float) $this->paid, 2),
            'isPaid' => (float) $this->paid > 0 && (float) $this->paid >= round((float) $this->rebate + (float) $this->line_commission, 2),
            'date' => Carbon::parse($this->last_earned_at)->toDateString(),
        ];
    }
}
