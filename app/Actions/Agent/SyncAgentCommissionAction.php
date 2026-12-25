<?php

namespace App\Actions\Agent;

use App\Models\AgentCommissionEntry;
use App\Models\AgentPayment;
use App\Models\ProductInvoice;
use App\Models\ServiceInvoice;
use Carbon\CarbonInterface;

/**
 * Task 217 — the agent's share follows what was collected, payment by payment and on its date, like
 * the employee commission (Task 191) and over the same steps (collectionSteps): an October invoice
 * settled in November earns its commission in November, and a partial one in proportion to each
 * payment.
 *
 * For each agent on the invoice the target = their full amount × the collected ratio (exactly full
 * once it reaches 1), and the difference from their ledger is a new entry. Idempotent, so
 * everything that moves the collected amount or the figures goes through it. Negatives appear only
 * in the last step, and in the due column never exceed the unpaid part (what was paid is not clawed
 * back). An agent removed by an edit has a zero target. Runs inside the caller's transaction.
 *
 * Task 283: $ratioBefore as in syncCommissionLedger — the whole difference lands on the refund day,
 * or now if that day was already included in an agent payout, and what the revision took away is
 * carried over even if the due amount was paid.
 */
class SyncAgentCommissionAction
{
    public function handle(ProductInvoice|ServiceInvoice $invoice, CarbonInterface $at, ?float $ratioBefore = null): void
    {
        $owed = $this->owed($invoice);
        $entries = $invoice->agentCommissionEntries()->lockForUpdate()->get();
        $sums = fn ($rows) => $rows->groupBy('agent_id')
            ->map(fn ($g) => array_map(fn ($c) => round((float) $g->sum($c), 2), array_combine(AgentCommissionEntry::AMOUNTS, AgentCommissionEntry::AMOUNTS)))
            ->all();
        $written = $sums($entries);
        $unpaid = $sums($entries->whereNull('agent_payment_id'));
        $owed += array_fill_keys(array_keys($written), array_fill_keys(AgentCommissionEntry::AMOUNTS, 0.0));

        if ($owed === []) {
            return;
        }

        $steps = $invoice->collectionSteps($at);
        $steps = $ratioBefore !== null ? array_slice($steps, -1) : $steps;
        $last = count($steps) - 1;
        $paidOut = $ratioBefore === null ? [] : array_filter(array_keys($owed), function (int $agentId) use ($entries, $invoice, $at) {
            $onDay = $entries->filter(fn (AgentCommissionEntry $e) => (int) $e->agent_id === $agentId && $e->earned_at->isSameDay($at));

            return $onDay->isNotEmpty()
                ? $onDay->contains(fn (AgentCommissionEntry $e) => $e->agent_payment_id !== null)
                : AgentPayment::query()->where('agent_id', $agentId)->where('branch_id', $invoice->branch_id)
                    ->whereDate('period_start', '<=', $at)->whereDate('period_end', '>=', $at)->exists();
        });

        foreach ($steps as $i => [$date, $ratio]) {
            foreach ($owed as $agentId => $full) {
                $delta = [];

                foreach ($full as $column => $amount) {
                    $d = round(($ratio >= 1.0 ? $amount : round($amount * $ratio, 2)) - ($written[$agentId][$column] ?? 0), 2);

                    if ($d < 0 && $i < $last) {
                        $d = 0.0;
                    } elseif ($d < 0 && in_array($column, ['rebate_amount', 'line_commission_amount'], true)) {
                        // The agent's due amount: what was paid out of it is not clawed back (M14).
                        $revised = $ratioBefore === null ? 0 : round($amount * $ratioBefore, 2) - round($amount * $ratio, 2);
                        $d = -round(min(-$d, max($unpaid[$agentId][$column] ?? 0, $revised, 0)), 2);
                    }

                    $delta[$column] = $d;
                }

                if (array_filter($delta) === []) {
                    continue;
                }

                $invoice->agentCommissionEntries()->create([
                    'agent_id' => $agentId,
                    'branch_id' => $invoice->branch_id,
                    ...$delta,
                    'earned_at' => in_array($agentId, $paidOut) ? now() : $date,
                ]);

                foreach ($delta as $column => $d) {
                    $written[$agentId][$column] = round(($written[$agentId][$column] ?? 0) + $d, 2);
                    $unpaid[$agentId][$column] = round(($unpaid[$agentId][$column] ?? 0) + $d, 2);
                }
            }
        }
    }

    /**
     * The agent's full entitlement on the invoice: a service invoice has one row per agent (there
     * may be several), while a product invoice has a single agent on its own row, without line
     * commissions.
     *
     * @return array<int, array<string, float>> agent_id ⇒ column ⇒ amount
     */
    public function owed(ProductInvoice|ServiceInvoice $invoice): array
    {
        $total = (float) $invoice->total_amount;

        if ($invoice instanceof ProductInvoice) {
            return $invoice->agent_id === null ? [] : [(int) $invoice->agent_id => [
                'sales_amount' => $total,
                'discount_amount' => (float) $invoice->agent_discount,
                'rebate_amount' => (float) $invoice->agent_rebate,
                'line_commission_amount' => 0.0,
            ]];
        }

        return $invoice->invoiceAgents()->get()->groupBy('agent_id')->map(fn ($rows) => [
            'sales_amount' => $total,
            'discount_amount' => (float) $rows->sum('discount_amount'),
            'rebate_amount' => (float) $rows->sum('rebate_amount'),
            'line_commission_amount' => (float) $rows->sum('line_commission_amount'),
        ])->all();
    }
}
