<?php

namespace App\Actions\Report;

use App\Support\IdList;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;

/**
 * Fold role restrictions into the raw request filters for any report.
 *
 * Branch-admins and accountants are pinned to their own branch; only super-admin may pick a branch
 * freely. The `$user->branchId` accessor already resolves the branch-admin `owner_id` indirection,
 * so no special-casing here.
 *
 * An unfiltered report shows TODAY only — every report opens on the current day and the user widens
 * the range from the filter modal. `from`/`to` are therefore never null, so callers can rely on a
 * bounded window when zero-filling days.
 *
 * Task 124: `branchIds` — the selected branches (empty = all), read by the sales report, the
 * dashboard (Task 128) and agent commissions (Task 233). `branchId` stays as it was for the other
 * reports: the branch when there is exactly one, otherwise null.
 * ponytail: the other reports use branchId; move another one to branchIds when asked for.
 *
 * Task 189: the accountant sees nothing older than the last 90 days — the range is silently clamped
 * to the floor, and the floor is shared with the page (`reportMinDate`) so it limits the date bar
 * in every report that goes through here, and only those.
 * ponytail: the floor is a constant 90 — make it a per-branch setting if asked.
 */
class ResolveReportScope
{
    /**
     * @return array{isSuper: bool, branchId: ?int, branchIds: list<int>, from: Carbon, to: Carbon}
     */
    public function handle(Request $request): array
    {
        $actor = $request->user();
        $isSuper = $actor->roleName?->isSuperAdmin() ?? false;
        // No branch means no scope: empty branchIds means "all branches", so it is never given to
        // anyone but a super admin.
        abort_if(! $isSuper && ! $actor->branchId, 403);
        // Anyone but a super admin is pinned to their own branch whatever they send.
        $branchIds = $isSuper ? IdList::parse($request->input('branch')) : array_filter([$actor->branchId]);

        $from = $request->filled('from')
            ? Carbon::parse($request->input('from'))->startOfDay()
            : Carbon::today()->startOfDay();
        $to = $request->filled('to')
            ? Carbon::parse($request->input('to'))->endOfDay()
            : Carbon::today()->endOfDay();

        if ($floor = $actor->roleName?->isAccountant() ? Carbon::today()->subDays(90) : null) {
            $from = $from->max($floor);
            $to = $to->max($from->copy()->endOfDay());
        }
        // Always written (null for non-accountants), so a previous request's floor does not linger
        // in the shared data.
        Inertia::share('reportMinDate', $floor?->toDateString());

        return [
            'isSuper' => $isSuper,
            'branchId' => count($branchIds) === 1 ? $branchIds[0] : null,
            'branchIds' => array_values($branchIds),
            'from' => $from,
            'to' => $to,
        ];
    }
}
