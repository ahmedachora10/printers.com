<?php

namespace App\Actions\ServiceInvoice\Concerns;

use App\Actions\Agent\SyncAgentCommissionAction;
use App\Enums\CommissionSourceTypeEnum;
use App\Models\CommissionLedger;
use App\Models\CommissionPayment;
use App\Models\ServiceInvoice;
use App\Models\ServiceInvoiceHelper;
use App\Models\ServiceInvoiceLine;
use Carbon\CarbonInterface;

/**
 * Persists a service invoice's calculated line rows and, once the invoice is
 * approved (paid), their immutable commission-ledger entries. Shared by create
 * and edit so a line is always shaped identically. Call inside the surrounding
 * transaction.
 *
 * Line rows are written up front (they exist the moment the invoice does), but
 * the commission ledger is deferred until the invoice is paid — an employee's
 * commission is only earned once the accountant approves the invoice, mirroring
 * how loyalty points are credited only on paid invoices. So a due invoice never
 * writes a ledger row (nothing to reverse if it is later cancelled), and payment
 * writes the ledger from the persisted lines — each partial payment its share
 * (task 191), approval the rest.
 */
trait WritesServiceInvoiceLines
{
    /**
     * Persist the invoice's line rows (no ledger). The tahazir flag is snapshotted
     * onto the line so the ledger can be written faithfully later, at payment time.
     *
     * @param  list<array<string, mixed>>  $lines  rows from CalculateServiceInvoiceAction
     */
    protected function writeLines(ServiceInvoice $invoice, array $lines): void
    {
        foreach ($lines as $line) {
            $created = $invoice->lines()->create([
                'branch_service_id' => $line['branch_service_id'],
                'service_name' => $line['service_name'],
                'notes' => $line['notes'] ?? null,
                'qty' => $line['qty'],
                'unit_price' => $line['unit_price'],
                'width_cm' => $line['width_cm'] ?? null,
                'height_cm' => $line['height_cm'] ?? null,
                // What unit_price measures: a meter price for a line priced by the meter, a unit
                // price otherwise.
                'unit_price_basis' => $line['unit_price_basis'] ?? null,
                'discount_pct' => $line['discount_pct'],
                'subtotal' => $line['subtotal'],
                'commission_pct' => $line['commission_pct'],
                'commission_fixed' => $line['commission_fixed'] ?? null,
                'commission_amount' => $line['commission_amount'],
                'materials_cost' => $line['materials_cost'] ?? 0,
                'materials_total' => $line['materials_total'] ?? 0,
                'deduct_materials' => $line['deduct_materials'] ?? true,
                'is_tahazir' => $line['is_tahazir'],
            ]);

            $created->lineAgents()->createMany($line['agents'] ?? []);
        }
    }

    /**
     * Helpers as the calculator computed them — a snapshot from which each one's commission row is
     * written on approval.
     *
     * @param  list<array<string, mixed>>  $helpers  rows from CalculateServiceInvoiceAction
     */
    protected function writeHelpers(ServiceInvoice $invoice, array $helpers): void
    {
        foreach ($helpers as $helper) {
            $invoice->helpers()->create($helper);
        }
    }

    /**
     * Task 191: commission follows collection. For each line (the invoice owner's) and each helper
     * the target = their commission × net collected ÷ total — exactly the full commission once the
     * total is reached — and the difference from the ledger is written as an immutable row.
     * Idempotent: a second call writes nothing, so everyone goes through it (payment, approval,
     * discount, edit, refund).
     *
     * Payments are walked in date order so each one's share is dated by it (item 4), then a last
     * step dated $at matches the target exactly. A negative difference is written only in the last
     * step and never exceeds the unpaid part (M14: what was paid is not clawed back). An approved
     * invoice's collected amount is its total, and refunds are subtracted from it. Runs inside the
     * caller's transaction.
     *
     * Task 283: revising a refund ($ratioBefore = the collected ratio before it) writes the whole
     * difference on the refund day ($at), not across the payment days, so it cancels the entry
     * where it was written. If that day was already paid out it is dated now: its period is closed,
     * and no later payout would pick up a difference in it. What the revision itself took away is
     * carried to the next payout even if the commission was paid (client answer 24/12), making the
     * unpaid part negative.
     */
    public function syncCommissionLedger(ServiceInvoice $invoice, CarbonInterface $at, ?float $ratioBefore = null): void
    {
        $key = fn (string $type, int $id, int $userId) => $type.'#'.$id.'#'.$userId;
        $entries = $invoice->ledgerEntries()->lockForUpdate()->get();
        $group = fn ($rows) => $rows->groupBy(fn (CommissionLedger $e) => $key($e->invoice_line_type, $e->invoice_line_id, $e->user_id))
            ->map(fn ($g) => round((float) $g->sum('amount'), 2))->all();
        $written = $group($entries);
        $unpaid = $group($entries->whereNull('paid_at'));

        $owed = [
            ...$invoice->helpers()->get()->map(fn ($h) => [$h, ServiceInvoiceHelper::class, $h->user_id]),
            ...$invoice->lines()->get()->map(fn ($l) => [$l, ServiceInvoiceLine::class, (int) $invoice->user_id]),
        ];

        $steps = $invoice->collectionSteps($at);
        $steps = $ratioBefore !== null ? array_slice($steps, -1) : $steps;
        $last = count($steps) - 1;
        $paidOut = $ratioBefore === null ? [] : collect($owed)->pluck(2)->unique()->filter(function ($userId) use ($entries, $at) {
            $onDay = $entries->filter(fn (CommissionLedger $e) => (int) $e->user_id === (int) $userId && $e->earned_at->isSameDay($at));

            // No entry on that day: was it closed by a commission payment covering it?
            return $onDay->isNotEmpty()
                ? $onDay->contains(fn (CommissionLedger $e) => $e->paid_at !== null)
                : CommissionPayment::query()->where('user_id', $userId)
                    ->whereDate('period_start', '<=', $at)->whereDate('period_end', '>=', $at)->exists();
        })->all();

        foreach ($steps as $i => [$date, $ratio]) {
            foreach ($owed as [$row, $type, $userId]) {
                $k = $key($type, $row->id, $userId);
                $full = (float) $row->commission_amount;
                $delta = round(($ratio >= 1.0 ? $full : round($full * $ratio, 2)) - ($written[$k] ?? 0), 2);

                if ($delta < 0) {
                    if ($i < $last) {
                        continue;
                    }

                    $revised = $ratioBefore === null ? 0 : round($full * $ratioBefore, 2) - round($full * $ratio, 2);
                    $delta = -round(min(-$delta, max($unpaid[$k] ?? 0, $revised, 0)), 2);
                }

                // A line without commission gets its zero row written once, as approval used to.
                if ($delta == 0 && ! ($i === $last && ! isset($written[$k]) && $full == 0)) {
                    continue;
                }

                CommissionLedger::create([
                    'user_id' => $userId,
                    'branch_id' => $invoice->branch_id,
                    'invoice_line_id' => $row->id,
                    'invoice_line_type' => $type,
                    'amount' => $delta,
                    'is_tahazir' => $row->is_tahazir,
                    'tier_applied' => null,
                    'source_type' => CommissionSourceTypeEnum::STANDARD,
                    'earned_at' => in_array($userId, $paidOut) ? now() : $date,
                ]);

                $written[$k] = round(($written[$k] ?? 0) + $delta, 2);
                $unpaid[$k] = round(($unpaid[$k] ?? 0) + $delta, 2);
            }
        }

        // Task 217: and the agent over the same steps — every caller of this function goes through
        // their ledger.
        app(SyncAgentCommissionAction::class)->handle($invoice, $at, $ratioBefore);
    }
}
