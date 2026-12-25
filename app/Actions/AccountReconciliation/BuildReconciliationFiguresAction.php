<?php

namespace App\Actions\AccountReconciliation;

use App\Http\Controllers\SalesReportController;

/**
 * Task 121 — live system figures for reconciling one day and branch.
 *
 * Net amount = "total after deducting cash expenses" (Task 119). The automatic part = every
 * non-network method (cash included) minus cash expenses, so the difference comes down to "devices
 * entered − network collections in the system".
 */
class BuildReconciliationFiguresAction
{
    public function __construct(private readonly SalesReportController $salesReport) {}

    /**
     * @return array{systemNet: float, autoBreakdown: list<array{name: string, total: float}>, autoTotal: float}
     */
    public function handle(int $branchId, string $date): array
    {
        $figures = $this->salesReport->reconciliationFigures($branchId, $date);

        $lines = collect($figures['methods'])
            ->reject(fn (array $m) => $m['isNetwork'])
            ->map(fn (array $m) => ['name' => $m['methodName'], 'total' => round($m['total'], 2)])
            ->values();

        if ($figures['cashExpenses'] != 0) {
            $lines->push(['name' => 'مصروفات النقد', 'total' => -$figures['cashExpenses']]);
        }

        return [
            'systemNet' => $figures['systemNet'],
            'autoBreakdown' => $lines->all(),
            'autoTotal' => round($lines->sum('total'), 2),
        ];
    }
}
