<?php

namespace App\Console\Commands;

use App\Actions\Agent\SyncAgentCommissionAction;
use App\Enums\InvoiceStatusEnum;
use App\Models\AgentCommissionEntry;
use App\Models\AgentPayment;
use App\Models\CommissionLedger;
use App\Models\CommissionPayment;
use App\Models\ProductInvoice;
use App\Models\ServiceInvoice;
use App\Models\ServiceInvoiceHelper;
use App\Models\ServiceInvoiceLine;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

/**
 * Task 283 (e) — a one-off command: refunds revised or undone before the fix had their commission
 * difference written on the revision day or across the payment days, so it is moved to the refund
 * day with two opposite rows.
 *
 * It shows without writing unless --apply is given. The sum does not change and paid entries are
 * untouched: a group with a paid entry on its affected days or covered by a payment, whose sum
 * differs from what is expected, or that moved for another reason (an invoice edit, a discount) is
 * listed for review and nothing is written for it.
 */
class RedateRefundCommissionsCommand extends Command
{
    protected $signature = 'commissions:redate-refunds
        {invoices?* : أرقام فواتير بعينها — وإلا كلّها}
        {--apply : اكتب التصحيح (الافتراضي عرضٌ فقط)}';

    protected $description = 'نقل فرق عمولة المرتجعات المعدَّلة إلى يوم المرتجع';

    public function handle(SyncAgentCommissionAction $agents): int
    {
        $apply = (bool) $this->option('apply');
        $only = $this->argument('invoices');
        $rows = [];
        $fixable = 0;

        $revisions = Activity::query()
            ->where('log_name', 'refunds')
            ->whereIn('description', ['refund updated', 'refund undone'])
            ->get(['subject_type', 'subject_id', 'created_at'])
            ->groupBy(fn (Activity $a) => $a->subject_type.'#'.$a->subject_id);

        foreach ($revisions as $of) {
            DB::transaction(function () use ($of, $agents, $apply, $only, &$rows, &$fixable) {
                /** @var ProductInvoice|ServiceInvoice|null $invoice */
                $invoice = $of[0]->subject_type::query()->lockForUpdate()->find($of[0]->subject_id);

                if ($invoice === null || ($only !== [] && ! in_array($invoice->invoice_number, $only, true))) {
                    return;
                }

                $events = $this->events($invoice);
                $refundDays = $invoice->refunds()->withTrashed()->pluck('created_at')->keyBy(fn ($at) => $at->toDateString());
                $known = [
                    ...array_map(fn ($e) => $e[0]->toDateString(), $events),
                    ...$refundDays->keys(),
                    ...$of->map(fn (Activity $a) => $a->created_at->toDateString()),
                ];

                foreach ($this->groups($invoice, $agents) as [$entries, $full, $userId, $isAgent]) {
                    $moves = $this->moves($entries, $full, $events);

                    if ($moves === []) {
                        continue;
                    }

                    $problem = $this->problem($moves, $entries, $known, $userId, $isAgent, (int) $invoice->branch_id);

                    if ($problem === null) {
                        $fixable++;

                        if ($apply) {
                            $this->write($moves, $entries, $refundDays);
                        }
                    }

                    $rows[] = [
                        $invoice->invoice_number,
                        User::withTrashed()->whereKey($userId)->value('name').($isAgent ? ' (مندوب)' : ''),
                        collect($moves)
                            ->map(fn ($by, $day) => $day.': '.implode(' / ', array_map(fn ($v) => sprintf('%+.2f', $v), array_filter($by))))
                            ->implode('  '),
                        $problem ?? ($apply ? 'صُحِّح' : 'يُصحَّح'),
                    ];
                }
            });
        }

        if ($rows === []) {
            $this->info('لا قيود تحتاج تصحيحاً.');

            return self::SUCCESS;
        }

        $this->table(['الفاتورة', 'الموظف', 'فرق كل يوم', 'النتيجة'], $rows);

        $apply
            ? $this->info("صُحِّح {$fixable} من ".count($rows).'.')
            : $this->warn("عرضٌ فقط — {$fixable} قابلة للتصحيح من ".count($rows).'. أعد التشغيل بـ --apply للتنفيذ.');

        return self::SUCCESS;
    }

    /**
     * What actually moved the net collected amount, in date order: payments, payment at the sale,
     * and standing refunds.
     *
     * @return list<array{0: CarbonInterface, 1: float}>
     */
    private function events(ProductInvoice|ServiceInvoice $invoice): array
    {
        $payments = $invoice->payments()->get(['amount', 'paid_at']);
        $events = $payments->map(fn ($p) => [$p->paid_at, (float) $p->amount])->all();
        $rest = round((float) $invoice->total_amount - (float) $payments->sum('amount'), 2);

        if ($rest > 0 && $invoice->paid_at !== null && ($payments->isEmpty() || $invoice->status === InvoiceStatusEnum::PAID)) {
            $events[] = [$invoice->paid_at, $rest];
        }

        foreach ($invoice->refunds()->get(['amount', 'created_at']) as $refund) {
            $events[] = [$refund->created_at, -(float) $refund->amount];
        }

        usort($events, fn ($a, $b) => $a[0] <=> $b[0]);

        $total = (float) $invoice->total_amount;
        $net = 0.0;

        // Amount ⇐ the net collected ratio after it.
        return array_map(function ($event) use (&$net, $total) {
            $net = round($net + $event[1], 2);

            return [$event[0], $total > 0 ? min(max($net / $total, 0), 1.0) : 1.0];
        }, $events);
    }

    /**
     * Entry groups: each line (or helper) for its owner, and each agent.
     *
     * @return list<array{0: Collection<int, CommissionLedger|AgentCommissionEntry>, 1: array<string, float>, 2: int, 3: bool}>
     */
    private function groups(ProductInvoice|ServiceInvoice $invoice, SyncAgentCommissionAction $agents): array
    {
        $groups = [];
        $owed = $agents->owed($invoice);

        foreach ($invoice->agentCommissionEntries()->orderBy('id')->get()->groupBy('agent_id') as $agentId => $entries) {
            if (isset($owed[$agentId])) {
                $groups[] = [$entries, $owed[$agentId], (int) $agentId, true];
            }
        }

        if ($invoice instanceof ServiceInvoice) {
            $full = [
                ServiceInvoiceLine::class => $invoice->lines()->pluck('commission_amount', 'id'),
                ServiceInvoiceHelper::class => $invoice->helpers()->pluck('commission_amount', 'id'),
            ];

            foreach ($invoice->ledgerEntries()->orderBy('id')->get()->groupBy(fn ($e) => $e->invoice_line_type.'#'.$e->invoice_line_id.'#'.$e->user_id) as $entries) {
                $commission = $full[$entries[0]->invoice_line_type][$entries[0]->invoice_line_id] ?? null;

                if ($commission !== null) {
                    $groups[] = [$entries, ['amount' => (float) $commission], (int) $entries[0]->user_id, false];
                }
            }
        }

        return $groups;
    }

    /**
     * Expected minus written, for each day where they differ.
     *
     * @return array<string, array<string, float>> day ⇒ column ⇒ difference
     */
    private function moves(Collection $entries, array $full, array $events): array
    {
        $diff = [];

        foreach ($full as $column => $amount) {
            $target = 0.0;
            foreach ($events as [$at, $ratio]) {
                $next = $ratio >= 1.0 ? $amount : round($amount * $ratio, 2);
                $diff[$at->toDateString()][$column] = ($diff[$at->toDateString()][$column] ?? 0) + $next - $target;
                $target = $next;
            }
            foreach ($entries as $entry) {
                $day = $entry->earned_at->toDateString();
                $diff[$day][$column] = ($diff[$day][$column] ?? 0) - (float) $entry->$column;
            }
        }

        ksort($diff);
        $diff = array_map(fn ($by) => array_map(fn ($v) => round($v, 2), $by), $diff);

        return array_filter($diff, fn ($by) => array_filter($by) !== []);
    }

    /** What prevents the automatic correction, or null. */
    private function problem(array $moves, Collection $entries, array $known, int $userId, bool $isAgent, int $branchId): ?string
    {
        foreach (array_keys(array_merge(...array_values($moves))) as $column) {
            if (round(array_sum(array_column($moves, $column)), 2) != 0) {
                return 'المجموع يخالف المتوقَّع — مراجعة يدوية';
            }
        }

        if (array_diff(array_keys($moves), $known) !== []) {
            return 'تحرّكت لسببٍ آخر — مراجعة يدوية';
        }

        foreach (array_keys($moves) as $day) {
            $stamped = $entries->contains(fn ($e) => $e->earned_at->toDateString() === $day
                && ($isAgent ? $e->agent_payment_id : $e->paid_at) !== null);

            $covered = ($isAgent
                ? AgentPayment::query()->where('agent_id', $userId)->where('branch_id', $branchId)
                : CommissionPayment::query()->where('user_id', $userId))
                ->whereDate('period_start', '<=', $day)->whereDate('period_end', '>=', $day)->exists();

            if ($stamped || $covered) {
                return 'صُرفت — لا تُمسّ';
            }
        }

        return null;
    }

    private function write(array $moves, Collection $entries, Collection $refundDays): void
    {
        foreach ($moves as $day => $by) {
            $template = $entries->last(fn ($e) => $e->earned_at->toDateString() === $day) ?? $entries->first();

            $row = $template->replicate([...AgentCommissionEntry::AMOUNTS, 'amount', 'paid_at', 'agent_payment_id'])->fill($by);
            $row->earned_at = $refundDays[$day] ?? ($template->earned_at->toDateString() === $day ? $template->earned_at : $day.' 12:00:00');
            $row->save();
        }
    }
}
