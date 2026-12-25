<?php

namespace App\Http\Controllers;

use App\Actions\AccountReconciliation\ApproveAccountReconciliationAction;
use App\Actions\AccountReconciliation\BuildReconciliationFiguresAction;
use App\Actions\AccountReconciliation\SaveAccountReconciliationAction;
use App\Http\Controllers\Concerns\BuildsPagedProps;
use App\Http\Requests\AccountReconciliation\StoreAccountReconciliationRequest;
use App\Models\AccountReconciliation;
use App\Models\Branch;
use App\Models\CardType;
use App\Models\NetworkDevice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Task 121 — account reconciliation: the system net against the devices entered + the methods
 * pulled automatically. One record per (branch + day), and the table follows the Task 122 layout.
 */
class AccountReconciliationController extends Controller
{
    use BuildsPagedProps;

    public function index(Request $request, BuildReconciliationFiguresAction $figures): Response
    {
        Gate::authorize('viewAny', AccountReconciliation::class);

        $user = $request->user();
        $isSuper = $user->roleName->isSuperAdmin();
        $branches = $isSuper ? Branch::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']) : collect();
        $branchId = $isSuper ? ($request->integer('branch') ?: $branches->first()?->id) : $user->branchId;
        abort_unless($branchId, 403);

        $date = $request->date('date')?->toDateString() ?? today()->toDateString();

        $reconciliation = AccountReconciliation::query()
            ->with(['devices.paymentMethod:id,name', 'creator:id,name', 'approvedBy:id,name', 'media'])
            ->where('branch_id', $branchId)
            ->where('date', $date)
            ->first();

        $live = $reconciliation?->isApproved() ? null : $figures->handle($branchId, $date);
        $systemNet = $live ? $live['systemNet'] : (float) $reconciliation->system_net;
        $autoTotal = $live ? $live['autoTotal'] : (float) $reconciliation->auto_total;

        // Task 144: the log has its own date range (the current month by default), separate from
        // the day of the open reconciliation.
        $historyFrom = $request->date('history_from')?->toDateString() ?? today()->startOfMonth()->toDateString();
        $historyTo = $request->date('history_to')?->toDateString() ?? today()->toDateString();
        $historyQuery = AccountReconciliation::query()
            ->where('branch_id', $branchId)
            ->whereBetween('date', [$historyFrom, $historyTo]);

        // Totals over approved ones only — the others have no frozen difference.
        $diff = 'devices_total + auto_total - system_net';
        $totals = (clone $historyQuery)->selectRaw(
            "SUM(CASE WHEN approved_at IS NOT NULL AND $diff > 0 THEN $diff ELSE 0 END) AS surplus,
             SUM(CASE WHEN approved_at IS NOT NULL AND $diff < 0 THEN -($diff) ELSE 0 END) AS shortage,
             SUM(CASE WHEN approved_at IS NULL THEN 1 ELSE 0 END) AS pending"
        )->toBase()->first();
        $surplus = round((float) $totals->surplus, 2);
        $shortage = round((float) $totals->shortage, 2);

        $history = $historyQuery
            ->with('approvedBy:id,name')
            ->orderByDesc('date')
            ->paginate(15)
            ->withQueryString();

        return Inertia::render('finance/reconciliation/index', [
            'filters' => ['branch' => $isSuper ? $branchId : null, 'date' => $date, 'historyFrom' => $historyFrom, 'historyTo' => $historyTo],
            'historyTotals' => [
                'surplus' => $surplus,
                'shortage' => $shortage,
                'net' => round($surplus - $shortage, 2),
                'pending' => (int) $totals->pending,
            ],
            'branches' => $branches,
            // Task 146: non-deleted ones + those this reconciliation refers to (even if disabled
            // since), so its lists do not come up empty.
            'networkDevices' => NetworkDevice::withTrashed()
                ->where('branch_id', $branchId)
                ->where(fn ($q) => $q->whereNull('deleted_at')
                    ->orWhereIn('id', $reconciliation?->devices->pluck('network_device_id')->filter() ?? []))
                ->orderByDesc('is_default')
                ->orderBy('name')
                ->get(['id', 'name', 'number', 'is_default'])
                ->map(fn (NetworkDevice $d) => ['id' => $d->id, 'name' => $d->name, 'number' => $d->number, 'isDefault' => $d->is_default]),
            'cardTypes' => CardType::withTrashed()
                ->where(fn ($q) => $q->where(fn ($live) => $live->whereNull('deleted_at')->visibleToBranch((int) $branchId))
                    ->orWhereIn('id', $reconciliation?->devices->pluck('card_type_id')->filter() ?? []))
                ->orderBy('id')
                ->get(['id', 'name']),
            'figures' => [
                'systemNet' => $systemNet,
                'autoTotal' => $autoTotal,
                'autoBreakdown' => $live ? $live['autoBreakdown'] : ($reconciliation->auto_breakdown ?? []),
                'frozen' => $live === null,
                // Task 283: a refund revised after approval — the system net as it stands now,
                // otherwise null.
                'changedNet' => $reconciliation?->figures_changed_at ? $figures->handle($branchId, $date)['systemNet'] : null,
            ],
            'reconciliation' => $reconciliation ? [
                'id' => $reconciliation->id,
                'devices' => $reconciliation->devices->map(fn ($d) => [
                    'networkDeviceId' => $d->network_device_id,
                    'cardTypeId' => $d->card_type_id,
                    // Rows from before Task 146 are shown with their method and text number only.
                    'paymentMethodName' => $d->paymentMethod?->name,
                    'deviceLabel' => $d->device_label,
                    'amount' => (float) $d->amount,
                ]),
                'notes' => $reconciliation->notes,
                'createdBy' => $reconciliation->creator?->name,
                'approvedBy' => $reconciliation->approvedBy?->name,
                'approvedAt' => $reconciliation->approved_at?->toIso8601String(),
                'canApprove' => $user->can('approve', $reconciliation),
                'canUnapprove' => $user->can('unapprove', $reconciliation),
                'settlementFileUrl' => $reconciliation->settlementFile()
                    ? route('reports.sales.settlement-file.show', $reconciliation)
                    : null,
            ] : null,
            // Only an approved one has a frozen difference; the others are opened by date to be
            // computed live.
            'history' => $this->pagedProp($history, fn (AccountReconciliation $r) => [
                'date' => $r->date,
                'devicesTotal' => (float) $r->devices_total,
                'systemNet' => $r->isApproved() ? (float) $r->system_net : null,
                // Task 180: "amount to reconcile" = system net − automatically pulled, like the
                // day's card.
                'networkSystem' => $r->isApproved() ? round((float) $r->system_net - (float) $r->auto_total, 2) : null,
                'approvedBy' => $r->approvedBy?->name,
                'difference' => $r->isApproved()
                    ? round((float) $r->devices_total + (float) $r->auto_total - (float) $r->system_net, 2)
                    : null,
                'approved' => $r->isApproved(),
                'changed' => $r->figures_changed_at !== null,
            ]),
        ]);
    }

    public function store(StoreAccountReconciliationRequest $request, SaveAccountReconciliationAction $action): RedirectResponse
    {
        $branchId = $request->branchId();
        abort_unless($branchId, 403);

        $action->handle(
            $branchId,
            $request->validated('date'),
            $request->validated('devices'),
            $request->validated('notes'),
            $request->user(),
        );

        return back()->with('success', 'تم حفظ المطابقة');
    }

    public function approve(AccountReconciliation $reconciliation, ApproveAccountReconciliationAction $action): RedirectResponse
    {
        Gate::authorize('approve', $reconciliation);
        $action->handle($reconciliation, request()->user());

        return back()->with('success', 'تم اعتماد المطابقة');
    }

    public function unapprove(AccountReconciliation $reconciliation, ApproveAccountReconciliationAction $action): RedirectResponse
    {
        Gate::authorize('unapprove', $reconciliation);
        $action->revert($reconciliation);

        return back()->with('success', 'تم إلغاء اعتماد المطابقة');
    }
}
