<?php

namespace App\Actions\Incentive;

use App\Support\IdList;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Filters shared by the incentives screen and its report: branch, employee, range and status.
 *
 * The parameter names are those of the report pages (`branch`, `employee`, `from`, `to`) so the
 * ready-made filter components — `useReportFilters` and the range bar — work on both screens
 * without translation. Branch limits are applied here as in ResolveReportScope: only the super
 * admin picks a branch, everyone else is pinned to their own.
 *
 * The range here is **optional**: the incentives screen is a management list that opens on all
 * periods, unlike the reports, which open on today. Whoever wants a non-empty default passes it
 * explicitly.
 */
class ResolveIncentiveScope
{
    /**
     * Task 246: branch, employee and status are lists ("3,7"), empty = all. `branchId` is the
     * branch when there is exactly one (for the option lists), otherwise null.
     *
     * @return array{isSuper: bool, branchId: ?int, branchIds: list<int>, userIds: list<int>, from: ?Carbon, to: ?Carbon, statuses: list<string>}
     */
    public function handle(Request $request, ?Carbon $defaultFrom = null, ?Carbon $defaultTo = null): array
    {
        $actor = $request->user();
        $isSuper = $actor->roleName?->isSuperAdmin() ?? false;

        $branchIds = $isSuper ? IdList::parse($request->input('branch')) : array_filter([$actor->branchId]);

        return [
            'isSuper' => $isSuper,
            'branchId' => count($branchIds) === 1 ? $branchIds[0] : null,
            'branchIds' => $branchIds,
            'userIds' => IdList::parse($request->input('employee')),
            'from' => $request->filled('from')
                ? Carbon::parse($request->input('from'))->startOfDay()
                : $defaultFrom?->copy()->startOfDay(),
            'to' => $request->filled('to')
                ? Carbon::parse($request->input('to'))->endOfDay()
                : $defaultTo?->copy()->endOfDay(),
            'statuses' => array_values(array_filter(explode(',', (string) $request->input('status')))),
        ];
    }
}
