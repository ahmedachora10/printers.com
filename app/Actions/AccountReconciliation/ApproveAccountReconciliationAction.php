<?php

namespace App\Actions\AccountReconciliation;

use App\Models\AccountReconciliation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Task 121 — approval freezes the system figures on the row: an invoice corrected afterwards does
 * not change the result of a closed day. Unapproving sets them back to null, so they are computed
 * live again.
 */
class ApproveAccountReconciliationAction
{
    public function __construct(private readonly BuildReconciliationFiguresAction $figures) {}

    public function handle(AccountReconciliation $reconciliation, User $actor): void
    {
        DB::transaction(function () use ($reconciliation, $actor) {
            $figures = $this->figures->handle($reconciliation->branch_id, $reconciliation->date);

            $reconciliation->update([
                'system_net' => $figures['systemNet'],
                'auto_total' => $figures['autoTotal'],
                'auto_breakdown' => $figures['autoBreakdown'],
                'approved_by' => $actor->id,
                'approved_at' => now(),
                'figures_changed_at' => null,
            ]);
        });
    }

    public function revert(AccountReconciliation $reconciliation): void
    {
        $reconciliation->update([
            'system_net' => null,
            'auto_total' => null,
            'auto_breakdown' => null,
            'approved_by' => null,
            'approved_at' => null,
            'figures_changed_at' => null,
        ]);
    }

    /**
     * Task 283 (client answer 24/12) — a refund revised on an approved day: the frozen figures
     * stay, and the reconciliation is flagged whenever the system figures differ from them so the
     * manager reviews it. A correction that restores them lifts the flag.
     */
    public function flagIfChanged(int $branchId, string $date): void
    {
        $reconciliation = AccountReconciliation::query()
            ->where('branch_id', $branchId)->where('date', $date)->whereNotNull('approved_at')->first();

        if ($reconciliation === null) {
            return;
        }

        $live = $this->figures->handle($branchId, $date);
        $changed = $live['systemNet'] != (float) $reconciliation->system_net
            || $live['autoTotal'] != (float) $reconciliation->auto_total
            || $live['autoBreakdown'] != $reconciliation->auto_breakdown;

        $reconciliation->update(['figures_changed_at' => $changed ? now() : null]);
    }
}
