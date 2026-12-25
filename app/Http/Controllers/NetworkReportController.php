<?php

namespace App\Http\Controllers;

use App\Actions\Report\ResolveReportScope;
use App\Exports\NetworkReportExport;
use App\Models\Branch;
use App\Models\CardType;
use App\Models\NetworkDevice;
use App\Support\IdList;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Task 146 — network amounts report: the device balance rows of account reconciliations, dated by
 * the reconciliation day, filtered by device and card type. Approved and unapproved together (like
 * the expenses report), told apart by the status column. Rows from before the task (no device) are
 * excluded.
 */
class NetworkReportController extends Controller
{
    public function index(Request $request, ResolveReportScope $resolveScope): Response
    {
        $scope = $this->scope($request, $resolveScope);
        $rows = $this->rows($scope);

        return Inertia::render('reports/network/index', [
            'rows' => $rows,
            'total' => round((float) $rows->sum('amount'), 2),
            'byCardType' => $this->groupTotals($rows, fn (array $r) => $r['cardTypeName']),
            'byDevice' => $this->groupTotals($rows, fn (array $r) => "{$r['deviceName']} — {$r['deviceNumber']}"),
            'filters' => [
                'from' => $scope['from']->toDateString(),
                'to' => $scope['to']->toDateString(),
                'branch' => $scope['isSuper'] && $scope['branchIds'] ? implode(',', $scope['branchIds']) : null,
                'device' => implode(',', $scope['deviceIds']) ?: null,
                'cardType' => implode(',', $scope['cardTypeIds']) ?: null,
            ],
            'defaultDate' => Carbon::today()->toDateString(),
            'branches' => $scope['isSuper'] ? Branch::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']) : [],
            'devices' => NetworkDevice::withTrashed()
                ->when($scope['branchIds'], fn ($q) => $q->whereIn('branch_id', $scope['branchIds']))
                ->orderBy('name')
                ->get(['id', 'name', 'number'])
                ->map(fn (NetworkDevice $d) => ['id' => $d->id, 'name' => "{$d->name} — {$d->number}"]),
            'cardTypes' => CardType::withTrashed()->visibleToBranch($scope['branchId'])->orderBy('id')->get(['id', 'name']),
            'isSuperAdmin' => $scope['isSuper'],
        ]);
    }

    public function export(Request $request, ResolveReportScope $resolveScope): BinaryFileResponse
    {
        return Excel::download(
            new NetworkReportExport($this->rows($this->scope($request, $resolveScope))),
            'network-report-'.now()->format('Y-m-d').'.xlsx',
        );
    }

    /**
     * Task 246: branch, device and card type are lists ("3,7"), empty = all.
     *
     * @return array{isSuper: bool, branchId: ?int, branchIds: list<int>, from: Carbon, to: Carbon, deviceIds: list<int>, cardTypeIds: list<int>}
     */
    private function scope(Request $request, ResolveReportScope $resolveScope): array
    {
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'device' => ['nullable', 'string'],
            'card_type' => ['nullable', 'string'],
        ]);

        return [
            ...$resolveScope->handle($request),
            'deviceIds' => IdList::parse($request->input('device')),
            'cardTypeIds' => IdList::parse($request->input('card_type')),
        ];
    }

    /**
     * One row per (reconciliation × device × card type), newest first. Feeds both the table and the
     * export.
     *
     * @param  array<string, mixed>  $scope
     * @return Collection<int, array<string, mixed>>
     */
    private function rows(array $scope): Collection
    {
        return DB::table('account_reconciliation_devices as d')
            ->join('account_reconciliations as r', 'r.id', '=', 'd.account_reconciliation_id')
            ->join('network_devices as n', 'n.id', '=', 'd.network_device_id')
            ->join('card_types as c', 'c.id', '=', 'd.card_type_id')
            ->join('branches as b', 'b.id', '=', 'r.branch_id')
            // DB::table bypasses soft deletes — a deleted reconciliation is excluded explicitly.
            ->whereNull('r.deleted_at')
            ->when($scope['branchIds'], fn (Builder $q) => $q->whereIn('r.branch_id', $scope['branchIds']))
            ->when($scope['deviceIds'], fn (Builder $q) => $q->whereIn('d.network_device_id', $scope['deviceIds']))
            ->when($scope['cardTypeIds'], fn (Builder $q) => $q->whereIn('d.card_type_id', $scope['cardTypeIds']))
            ->whereBetween('r.date', [$scope['from']->toDateString(), $scope['to']->toDateString()])
            ->orderByDesc('r.date')
            ->orderBy('n.name')
            ->orderBy('c.id')
            ->get(['d.id', 'r.date', 'b.name as branch_name', 'n.name as device_name', 'd.device_label',
                'c.name as card_type_name', 'd.amount', 'r.approved_at'])
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'date' => Carbon::parse($row->date)->toDateString(),
                'branchName' => $row->branch_name,
                'deviceName' => $row->device_name,
                'deviceNumber' => $row->device_label,
                'cardTypeName' => $row->card_type_name,
                'amount' => (float) $row->amount,
                'approved' => $row->approved_at !== null,
            ]);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return list<array{name: string, count: int, total: float}>
     */
    private function groupTotals(Collection $rows, callable $key): array
    {
        return $rows->groupBy($key)
            ->map(fn (Collection $g, string $name) => ['name' => $name, 'count' => $g->count(), 'total' => round((float) $g->sum('amount'), 2)])
            ->sortByDesc('total')
            ->values()
            ->all();
    }
}
