<?php

namespace App\Http\Controllers;

use App\Actions\Report\BuildReportDayRange;
use App\Actions\Report\ExcludeReturnedCommission;
use App\Actions\Report\ResolveReportScope;
use App\Enums\InvoiceStatusEnum;
use App\Enums\StockMovementTypeEnum;
use App\Exports\DailyReportExport;
use App\Http\Requests\Report\DailyReportFilterRequest;
use App\Models\Branch;
use App\Models\Expense;
use App\Models\ProductInvoice;
use App\Models\ServiceInvoice;
use App\Models\User;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Daily employee/branch report: one row per calendar day with product and service sales **including
 * VAT** (Task 58), realized employee commission, purchases (expenses + received stock), VAT, and
 * the remaining cash amount. VAT is the tax inside "collected", not inside "total" (Task 139).
 *
 * Task 181: "collected" is whole with refunds not subtracted, "remaining amount" = collected −
 * refunds − purchases, and "after commission" = remaining − employee commission. VAT is not
 * subtracted — while the sales report and dashboard stay on the pre-VAT net (Task 37).
 *
 * Sales count only after the accountant approves: the report includes approved invoices alone (paid
 * or partially paid), dated **on their approval day**, not their creation day. An invoice raised by
 * an employee stays out of the report until the accountant approves it, then appears on the
 * approval day — so a past day's report does not change after it was printed. The approval day is
 * the first payment's day if there are payments (a deposit is an approval in itself, and the
 * invoice enters at its full value, not the deposit's), otherwise paid_at.
 *
 * Commission comes from the realized commission_ledger dated by earned_at, and purchases combine
 * expenses and purchase-order receipts. When at least one employee is selected the
 * purchases/remaining columns are hidden, since those are a branch-level figure not attributable to
 * individual salespeople.
 *
 * Beside those accrual figures sits "collected": the money that actually came in that day, read
 * from invoice_payments (deposit + later payments) and dated by each payment. It is deliberately
 * not the same number as "total" — a day may approve an invoice on its deposit alone while "total"
 * takes its whole value, and may collect later instalments of invoices approved on earlier days. An
 * invoice settled outright at the till carries no payment rows, so its whole total is counted on
 * its paid_at day.
 *
 * Several employees may be selected at once. With two or more the report turns "detailed": one row
 * per (day × employee) followed by a per-day total row. With none or exactly one it keeps the plain
 * one-row-per-day shape.
 */
class DailyReportController extends Controller
{
    public function __construct(private readonly BuildReportDayRange $dayRange) {}

    public function index(DailyReportFilterRequest $request, ResolveReportScope $resolveScope): Response
    {
        $scope = $resolveScope->handle($request);
        $employeeIds = $this->employeeFilter($request);
        $detailed = count($employeeIds) > 1;

        $rows = $this->rows($scope, $employeeIds, $detailed);

        return Inertia::render('reports/daily/index', [
            'rows' => $rows,
            'totals' => $this->totals($rows, $employeeIds === []),
            'showPurchases' => $employeeIds === [],
            'detailed' => $detailed,
            'filters' => [
                'from' => $scope['from']?->toDateString(),
                'to' => $scope['to']?->toDateString(),
                'branch' => $scope['isSuper'] && $scope['branchIds'] ? implode(',', $scope['branchIds']) : null,
                'employee' => $employeeIds !== [] ? implode(',', $employeeIds) : null,
            ],
            // The "cleared" value of the date fields — the report opens on today,
            // so the client treats today as the default and not as a live filter.
            'defaultDate' => Carbon::today()->toDateString(),
            'branches' => $scope['isSuper']
                ? Branch::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                : [],
            'employees' => User::invoiceRaiserOptions($scope['branchIds']),
            'isSuperAdmin' => $scope['isSuper'],
        ]);
    }

    public function export(DailyReportFilterRequest $request, ResolveReportScope $resolveScope): BinaryFileResponse|HttpResponse
    {
        $scope = $resolveScope->handle($request);
        $employeeIds = $this->employeeFilter($request);
        $detailed = count($employeeIds) > 1;

        return Excel::download(
            new DailyReportExport($this->rows($scope, $employeeIds, $detailed), $employeeIds === [], $detailed),
            'daily-report-'.now()->format('Y-m-d').'.xlsx',
        );
    }

    /**
     * Only super-admin, branch-admin and accountant reach this report, so the
     * employee filter is a free selection (never forced to the actor's own id).
     * The request normalizes the raw input into a list of ids.
     *
     * @return array<int, int>
     */
    private function employeeFilter(DailyReportFilterRequest $request): array
    {
        return collect((array) $request->input('employee', []))
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Build the merged rows across all sources, sorted chronologically. In
     * detailed mode each day yields one row per employee (ordered by name)
     * followed by that day's total row; otherwise one row per day.
     *
     * @param  array{isSuper: bool, branchIds: list<int>, from: ?Carbon, to: ?Carbon}  $scope
     * @param  array<int, int>  $employeeIds
     * @return Collection<int, array<string, mixed>>
     */
    private function rows(array $scope, array $employeeIds, bool $detailed): Collection
    {
        $names = $detailed ? $this->employeeNames($employeeIds) : [];
        $showPurchases = $employeeIds === [];

        /** @var array<string, array<int, array<string, mixed>>> $buckets day => employee id (0 = whole day) => row */
        $buckets = [];

        // Captures $buckets by reference so each source can seed a fresh row.
        $ensure = function (string $day, int $employeeId) use (&$buckets, $names): void {
            $buckets[$day][$employeeId] ??= [
                'date' => $day,
                'employeeId' => $employeeId !== 0 ? $employeeId : null,
                'employeeName' => $employeeId !== 0 ? ($names[$employeeId] ?? '—') : null,
                'isTotal' => false,
                'products' => 0.0,
                'services' => 0.0,
                // Task 93: shipping is outside "services" and inside "total" — so what was sold
                // stays a sale, and what the customer paid keeps matching the collected amount.
                'shipping' => 0.0,
                'total' => 0.0,
                'collected' => 0.0,
                'refunds' => 0.0,
                'commission' => 0.0,
                'purchases' => 0.0,
                'remaining' => 0.0,
                'vat' => 0.0,
            ];
        };

        // Seed every day of the range up front so a quiet day still gets a row
        // reading 0.00 instead of dropping out of the table. In detailed mode a
        // day yields one row per selected employee, matching the populated days.
        foreach ($this->dayRange->handle($scope) as $day) {
            if ($detailed) {
                foreach ($employeeIds as $employeeId) {
                    $ensure($day, $employeeId);
                }
            } else {
                $ensure($day, 0);
            }
        }

        foreach ([ProductInvoice::class => 'products', ServiceInvoice::class => 'services'] as $model => $key) {
            foreach ($this->invoiceDaily($model, $scope, $employeeIds, $detailed) as $row) {
                $day = (string) $row->day;
                $employeeId = $detailed ? (int) $row->user_id : 0;
                $ensure($day, $employeeId);
                $buckets[$day][$employeeId][$key] += (float) $row->gross;
                $buckets[$day][$employeeId]['shipping'] += (float) $row->shipping;
                // The total adds sales and shipping together: it is what is on the invoice, and it
                // faces the "collected" column so the match between them holds.
                $buckets[$day][$employeeId]['total'] += (float) $row->gross + (float) $row->shipping;
            }
        }

        foreach ($this->collectedDaily($scope, $employeeIds, $detailed) as $row) {
            $day = (string) $row->day;
            $employeeId = $detailed ? (int) $row->user_id : 0;
            $ensure($day, $employeeId);
            $buckets[$day][$employeeId]['collected'] += (float) $row->collected;
            $buckets[$day][$employeeId]['vat'] += (float) $row->vat;
        }

        // Refunds are shown in their column and subtracted from the remainder on the return day
        // (Tasks 172, 181).
        foreach ($this->refundsDaily($scope, $employeeIds, $detailed) as $row) {
            $day = (string) $row->day;
            $employeeId = $detailed ? (int) $row->user_id : 0;
            $ensure($day, $employeeId);
            $buckets[$day][$employeeId]['refunds'] += (float) $row->refunded;
            // VAT follows collection: whatever is subtracted from it has its VAT subtracted too.
            $buckets[$day][$employeeId]['vat'] -= (float) $row->refunded_vat;
        }

        foreach ($this->commissionDaily($scope, $employeeIds, $detailed) as $row) {
            $day = (string) $row->day;
            $employeeId = $detailed ? (int) $row->user_id : 0;
            $ensure($day, $employeeId);
            $buckets[$day][$employeeId]['commission'] += (float) $row->commission;
        }

        // Purchases are a branch-level figure; skip them when filtering employees.
        if ($showPurchases) {
            foreach ($this->purchasesDaily($scope) as $day => $amount) {
                $ensure($day, 0);
                $buckets[$day][0]['purchases'] += $amount;
            }
        }

        ksort($buckets);

        $rows = [];

        foreach ($buckets as $day => $dayRows) {
            uasort($dayRows, fn (array $a, array $b) => strcmp((string) $a['employeeName'], (string) $b['employeeName']));

            foreach ($dayRows as $row) {
                $row['vat'] = round($row['vat'], 2);
                // Task 181 — see the class docblock.
                $row['remaining'] = $showPurchases
                    ? $row['collected'] - $row['refunds'] - $row['purchases']
                    : 0.0;
                $row['afterCommission'] = $showPurchases
                    ? $row['remaining'] - $row['commission']
                    : 0.0;

                $rows[] = $row;
            }

            if ($detailed) {
                $rows[] = $this->dayTotalRow((string) $day, $dayRows);
            }
        }

        return collect($rows);
    }

    /**
     * Closing row summing every employee row of a single day (detailed mode).
     * Purchases/remaining stay zero — they are hidden whenever employees are
     * filtered.
     *
     * @param  array<int, array<string, mixed>>  $dayRows
     * @return array<string, mixed>
     */
    private function dayTotalRow(string $day, array $dayRows): array
    {
        $sum = fn (string $key): float => (float) array_sum(array_column($dayRows, $key));

        return [
            'date' => $day,
            'employeeId' => null,
            'employeeName' => null,
            'isTotal' => true,
            'products' => $sum('products'),
            'shipping' => $sum('shipping'),
            'services' => $sum('services'),
            'total' => $sum('total'),
            'collected' => $sum('collected'),
            'refunds' => $sum('refunds'),
            'commission' => $sum('commission'),
            'purchases' => 0.0,
            'remaining' => 0.0,
            'afterCommission' => 0.0,
            'vat' => $sum('vat'),
        ];
    }

    /**
     * Sales (VAT-inclusive) and shipping for one invoice table, grouped by the day
     * the accountant approved the invoice (and by employee in detailed mode).
     * Only approved invoices are counted; soft-deleted rows are filtered
     * explicitly because DB::table() bypasses the SoftDeletes scope.
     *
     * @param  class-string<ProductInvoice|ServiceInvoice>  $model
     * @param  array<string, mixed>  $scope
     * @param  array<int, int>  $employeeIds
     * @return Collection<int, \stdClass>
     */
    private function invoiceDaily(string $model, array $scope, array $employeeIds, bool $detailed): Collection
    {
        $table = (new $model)->getTable();

        // Approval day = the day of the first payment received on the invoice, otherwise paid_at
        // for one the accountant approved in one go without payment rows. Picking the **first**
        // payment rather than the last is what fixes the row in place: an invoice with a deposit is
        // recorded on its deposit day and does not jump to another when its settlement completes
        // and paid_at changes.
        $approvedAt = 'COALESCE(fp.first_paid_at, '.$table.'.paid_at)';

        $firstPayment = DB::table('invoice_payments')
            ->where('invoice_type', $model)
            ->groupBy('invoice_id')
            ->select('invoice_id', DB::raw('MIN(paid_at) as first_paid_at'));

        // **VAT included** (Task 58, notes 02/03/1448): the client reads "total sales" as what is
        // on the invoice, not its net, so the figure showed 100 while "collected" was 115 on the
        // same day. The name `gross` is explicit so it is not read as net. VAT stays in its display
        // column, and neither the sales report nor the dashboard changed — both are net by the Task
        // 37 decision, and mixing the two gives two figures under one name. Task 93: the delivery
        // fee is subtracted from service sales and shown in its own column — shipping money is a
        // driver's wage, not the center's sale, and leaving it inside `gross` inflates the day's
        // sales with what nobody sold. Product invoices have no shipping column, so they read zero.
        $shipping = $table === 'service_invoices' ? $table.'.shipping_fee' : '0';

        $columns = [
            DB::raw('DATE('.$approvedAt.') as day'),
            DB::raw('COALESCE(SUM('.$table.'.total_amount - '.$shipping.'), 0) as gross'),
            DB::raw('COALESCE(SUM('.$shipping.'), 0) as shipping'),
        ];

        if ($detailed) {
            $columns[] = $table.'.user_id';
        }

        return DB::table($table)
            ->leftJoinSub($firstPayment, 'fp', 'fp.invoice_id', '=', $table.'.id')
            // The accountant has not approved a due one yet, and cancelled and returned ones are
            // outside sales anyway. Task 172: a fully returned one remains a sale on its approval
            // day, and its refund is subtracted on the return day (refundsDaily). One returned
            // while due has no approval day, so the guard below drops it.
            ->whereIn($table.'.status', [...InvoiceStatusEnum::approved(), InvoiceStatusEnum::RETURNED->value])
            ->whereNull($table.'.deleted_at')
            // A guard against an approved row with no approval date at all (old data): DATE(NULL)
            // would have opened an empty day in the report.
            ->whereRaw($approvedAt.' is not null')
            ->when($scope['branchIds'], fn ($q) => $q->whereIn($table.'.branch_id', $scope['branchIds']))
            ->when($employeeIds !== [], fn ($q) => $q->whereIn($table.'.user_id', $employeeIds))
            ->when($scope['from'], fn ($q) => $q->whereRaw($approvedAt.' >= ?', [$scope['from']]))
            ->when($scope['to'], fn ($q) => $q->whereRaw($approvedAt.' <= ?', [$scope['to']]))
            ->groupBy(DB::raw('DATE('.$approvedAt.')'))
            ->when($detailed, fn ($q) => $q->groupBy($table.'.user_id'))
            ->get($columns);
    }

    /**
     * What was actually collected each day: the invoice's payments (deposit + later ones) dated on
     * the day received, plus invoices paid at the sale without payment rows, recorded at their full
     * total on their paid day. In detailed mode a payment is attributed to its invoice's creator.
     *
     * @param  array<string, mixed>  $scope
     * @param  array<int, int>  $employeeIds
     * @return Collection<int, \stdClass>
     */
    private function collectedDaily(array $scope, array $employeeIds, bool $detailed): Collection
    {
        $rows = collect();

        foreach ([ProductInvoice::class, ServiceInvoice::class] as $model) {
            $table = (new $model)->getTable();

            $columns = [
                DB::raw('DATE(p.paid_at) as day'),
                DB::raw('COALESCE(SUM(p.amount), 0) as collected'),
                // Task 139: a payment's VAT at its invoice's rate (not a fixed 15% — a branch may
                // change it).
                DB::raw('COALESCE(SUM(p.amount * i.vat_amount * 1.0 / NULLIF(i.total_amount, 0)), 0) as vat'),
            ];

            $direct = [
                DB::raw('DATE(i.paid_at) as day'),
                DB::raw('COALESCE(SUM(i.total_amount), 0) as collected'),
                DB::raw('COALESCE(SUM(i.vat_amount), 0) as vat'),
            ];

            if ($detailed) {
                $columns[] = 'i.user_id';
                $direct[] = 'i.user_id';
            }

            $payments = DB::table('invoice_payments as p')
                ->join($table.' as i', 'i.id', '=', 'p.invoice_id')
                ->where('p.invoice_type', $model)
                ->whereNull('i.deleted_at')
                ->where('i.status', '!=', InvoiceStatusEnum::CANCELLED->value)
                ->when($scope['branchIds'], fn ($q) => $q->whereIn('i.branch_id', $scope['branchIds']))
                ->when($employeeIds !== [], fn ($q) => $q->whereIn('i.user_id', $employeeIds))
                ->when($scope['from'], fn ($q) => $q->where('p.paid_at', '>=', $scope['from']))
                ->when($scope['to'], fn ($q) => $q->where('p.paid_at', '<=', $scope['to']))
                ->groupBy(DB::raw('DATE(p.paid_at)'))
                ->when($detailed, fn ($q) => $q->groupBy('i.user_id'))
                ->get($columns);

            $settledAtTill = DB::table($table.' as i')
                ->whereNull('i.deleted_at')
                ->whereIn('i.status', [InvoiceStatusEnum::PAID->value, InvoiceStatusEnum::RETURNED->value])
                ->whereNotNull('i.paid_at')
                ->whereNotExists(fn ($q) => $q->from('invoice_payments as p')
                    ->where('p.invoice_type', $model)
                    ->whereColumn('p.invoice_id', 'i.id'))
                ->when($scope['branchIds'], fn ($q) => $q->whereIn('i.branch_id', $scope['branchIds']))
                ->when($employeeIds !== [], fn ($q) => $q->whereIn('i.user_id', $employeeIds))
                ->when($scope['from'], fn ($q) => $q->where('i.paid_at', '>=', $scope['from']))
                ->when($scope['to'], fn ($q) => $q->where('i.paid_at', '<=', $scope['to']))
                ->groupBy(DB::raw('DATE(i.paid_at)'))
                ->when($detailed, fn ($q) => $q->groupBy('i.user_id'))
                ->get($direct);

            $rows = $rows->concat($payments)->concat($settledAtTill);
        }

        return $rows;
    }

    /**
     * What was actually refunded to customers each day, dated on the day the refund was recorded.
     * Includes partial and full refunds, attributed in detailed mode to the invoice creator rather
     * than whoever recorded the refund — it affects that employee's sales, not whoever carried out
     * the refund.
     *
     * The refunds table used to be left out of this report entirely, inflating collections by the
     * value of every partial refund.
     *
     * Task 172: every refund is subtracted in full on the return day, partial or full — so the sale
     * of a fully returned invoice stays on its approval day (invoiceDaily/collectedDaily) instead
     * of disappearing from it.
     *
     * @param  array<string, mixed>  $scope
     * @param  array<int, int>  $employeeIds
     * @return Collection<int, \stdClass>
     */
    private function refundsDaily(array $scope, array $employeeIds, bool $detailed): Collection
    {
        $rows = collect();

        foreach ([ProductInvoice::class, ServiceInvoice::class] as $model) {
            $table = (new $model)->getTable();

            $columns = [
                DB::raw('DATE(r.created_at) as day'),
                DB::raw('COALESCE(SUM(r.amount), 0) as refunded'),
                DB::raw('COALESCE(SUM(r.amount * i.vat_amount * 1.0 / NULLIF(i.total_amount, 0)), 0) as refunded_vat'),
            ];

            if ($detailed) {
                $columns[] = 'i.user_id';
            }

            $rows = $rows->concat(
                DB::table('refunds as r')
                    ->join($table.' as i', 'i.id', '=', 'r.invoice_id')
                    ->where('r.invoice_type', $model)
                    ->whereNull('r.deleted_at')
                    ->whereNull('i.deleted_at')
                    ->when($scope['branchIds'], fn ($q) => $q->whereIn('r.branch_id', $scope['branchIds']))
                    ->when($employeeIds !== [], fn ($q) => $q->whereIn('i.user_id', $employeeIds))
                    ->when($scope['from'], fn ($q) => $q->where('r.created_at', '>=', $scope['from']))
                    ->when($scope['to'], fn ($q) => $q->where('r.created_at', '<=', $scope['to']))
                    ->groupBy(DB::raw('DATE(r.created_at)'))
                    ->when($detailed, fn ($q) => $q->groupBy('i.user_id'))
                    ->get($columns)
            );
        }

        return $rows;
    }

    /**
     * Realized commission (commission_ledger) grouped by earned_at day (and by employee in detailed
     * mode).
     *
     * The unpaid rows of returned invoices are dropped, just as the commission report does (Task
     * 10), through the shared ExcludeReturnedCommission — otherwise the two reports would give
     * different figures for the same day.
     *
     * @param  array<string, mixed>  $scope
     * @param  array<int, int>  $employeeIds
     * @return Collection<int, \stdClass>
     */
    private function commissionDaily(array $scope, array $employeeIds, bool $detailed): Collection
    {
        $columns = [
            DB::raw('DATE(earned_at) as day'),
            DB::raw('COALESCE(SUM(amount), 0) as commission'),
        ];

        if ($detailed) {
            $columns[] = 'user_id';
        }

        $query = DB::table('commission_ledger')
            ->when($scope['branchIds'], fn ($q) => $q->whereIn('branch_id', $scope['branchIds']))
            ->when($employeeIds !== [], fn ($q) => $q->whereIn('user_id', $employeeIds))
            ->when($scope['from'], fn ($q) => $q->where('earned_at', '>=', $scope['from']))
            ->when($scope['to'], fn ($q) => $q->where('earned_at', '<=', $scope['to']));

        ExcludeReturnedCommission::apply($query);

        return $query
            ->groupBy(DB::raw('DATE(earned_at)'))
            ->when($detailed, fn ($q) => $q->groupBy('user_id'))
            ->get($columns);
    }

    /**
     * Purchases per day = branch expenses (by expense date) + received stock
     * value (purchase_in movements, qty × unit_cost, by movement date). Both
     * halves are merged into a single day => amount map.
     *
     * @param  array<string, mixed>  $scope
     * @return array<string, float>
     */
    private function purchasesDaily(array $scope): array
    {
        $daily = [];

        $expenses = DB::table('expenses')
            ->whereNull('deleted_at')
            // Task 123: approved and unapproved together — approval locks editing, it does not
            // decide what counts. Task 157: an employee request, however, is not counted before the
            // accountant accepts it.
            ->where(Expense::counted())
            ->when($scope['branchIds'], fn ($q) => $q->whereIn('branch_id', $scope['branchIds']))
            ->when($scope['from'], fn ($q) => $q->where('date', '>=', $scope['from']))
            ->when($scope['to'], fn ($q) => $q->where('date', '<=', $scope['to']))
            ->groupBy('date')
            ->get([
                DB::raw('DATE(date) as day'),
                DB::raw('COALESCE(SUM(total), 0) as amount'),
            ]);

        foreach ($expenses as $row) {
            $day = (string) $row->day;
            $daily[$day] = ($daily[$day] ?? 0.0) + (float) $row->amount;
        }

        $stock = DB::table('stock_movements')
            ->where('type', StockMovementTypeEnum::PURCHASE_IN->value)
            ->when($scope['branchIds'], fn ($q) => $q->whereIn('branch_id', $scope['branchIds']))
            ->when($scope['from'], fn ($q) => $q->where('created_at', '>=', $scope['from']))
            ->when($scope['to'], fn ($q) => $q->where('created_at', '<=', $scope['to']))
            ->groupBy(DB::raw('DATE(created_at)'))
            ->get([
                DB::raw('DATE(created_at) as day'),
                DB::raw('COALESCE(SUM(qty * unit_cost), 0) as amount'),
            ]);

        foreach ($stock as $row) {
            $day = (string) $row->day;
            $daily[$day] = ($daily[$day] ?? 0.0) + (float) $row->amount;
        }

        return $daily;
    }

    /**
     * Column grand totals across every day in the report. Per-day total rows are
     * skipped so detailed mode does not count its figures twice.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, float|int>
     */
    private function totals(Collection $rows, bool $showPurchases): array
    {
        $details = $rows->reject(fn (array $row) => $row['isTotal']);

        return [
            'dayCount' => $details->pluck('date')->unique()->count(),
            'products' => (float) $details->sum('products'),
            'services' => (float) $details->sum('services'),
            'shipping' => (float) $details->sum('shipping'),
            'total' => (float) $details->sum('total'),
            'collected' => (float) $details->sum('collected'),
            'refunds' => (float) $details->sum('refunds'),
            'commission' => (float) $details->sum('commission'),
            'purchases' => $showPurchases ? (float) $details->sum('purchases') : 0.0,
            'remaining' => $showPurchases ? (float) $details->sum('remaining') : 0.0,
            'afterCommission' => $showPurchases ? (float) $details->sum('afterCommission') : 0.0,
            'vat' => (float) $details->sum('vat'),
        ];
    }

    /**
     * id => name map for the employees carrying the detailed rows.
     *
     * @param  array<int, int>  $employeeIds
     * @return array<int, string>
     */
    private function employeeNames(array $employeeIds): array
    {
        return User::query()
            ->whereKey($employeeIds)
            ->pluck('name', 'id')
            ->mapWithKeys(fn ($name, $id) => [(int) $id => (string) $name])
            ->all();
    }
}
