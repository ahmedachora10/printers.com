<?php

namespace App\Http\Controllers;

use App\Actions\Report\BuildReportDayRange;
use App\Actions\Report\CollectionEvents;
use App\Actions\Report\ResolveReportScope;
use App\Enums\InvoiceStatusEnum;
use App\Http\Requests\Report\AnalyticsFilterRequest;
use App\Models\Branch;
use App\Models\ServiceInvoiceLine;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class AnalyticsController extends Controller
{
    private const TABLES = ['product_invoices', 'service_invoices'];

    /**
     * Number of collected invoices: a refund is a negative event, not an invoice, and two payments
     * are one invoice.
     */
    private const COUNT_EXPR = 'COUNT(DISTINCT CASE WHEN events.realized > 0 THEN events.invoice_id END)';

    /** Beyond this span zero-filling would bloat the payload; only actual days are sent. */
    private const MAX_FILLED_DAYS = BuildReportDayRange::MAX_DAYS;

    /**
     * Task 283 — the revenue charts (daily, type, employees, branches) come from collection events
     * like the sales report: each payment on the day it was received, and a refund negative on the
     * day it was recorded. "Busiest times" and "top services" measure demand on invoices and their
     * lines, and a refund is not attributed to a line, so it is not subtracted from them.
     */
    public function __construct(private readonly CollectionEvents $events) {}

    public function index(AnalyticsFilterRequest $request, ResolveReportScope $resolveScope): Response
    {
        // ResolveReportScope opens every report on the current day; widening the
        // window is the filter modal's job.
        $scope = $resolveScope->handle($request);

        $daily = $this->dailyRevenue($scope);

        return Inertia::render('analytics/index', [
            'dailyRevenue' => $daily,
            'salesByType' => [
                'product' => array_sum(array_column($daily, 'product')),
                'service' => array_sum(array_column($daily, 'service')),
            ],
            'hourlySales' => $this->hourlySales($scope),
            'topServices' => $this->topServices($scope),
            'employeePerformance' => $this->employeePerformance($scope),
            'byBranch' => $scope['isSuper'] ? $this->byBranch($scope) : [],
            'loyalty' => [
                'tierDistribution' => $this->tierDistribution($scope),
                'pointsMonthly' => $this->pointsMonthly($scope),
            ],
            'filters' => [
                'from' => $scope['from']->toDateString(),
                'to' => $scope['to']->toDateString(),
                'branch' => $scope['isSuper'] && $scope['branchId'] ? (string) $scope['branchId'] : null,
            ],
            'branches' => $scope['isSuper']
                ? Branch::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                : [],
            'isSuperAdmin' => $scope['isSuper'],
        ]);
    }

    /**
     * Daily collected revenue, net of refunds, with product and service series. Days without sales
     * are zero-filled so the line stays continuous, unless the range is too
     * wide to send one point per day.
     *
     * @param  array<string, mixed>  $scope
     * @return array<int, array{date: string, product: float, service: float}>
     */
    private function dailyRevenue(array $scope): array
    {
        $days = [];

        $span = (int) $scope['from']->copy()->startOfDay()->diffInDays($scope['to']) + 1;
        if ($span <= self::MAX_FILLED_DAYS) {
            for ($i = 0; $i < $span; $i++) {
                $key = $scope['from']->copy()->addDays($i)->toDateString();
                $days[$key] = ['date' => $key, 'product' => 0.0, 'service' => 0.0];
            }
        }

        foreach (self::TABLES as $table) {
            $series = $table === 'product_invoices' ? 'product' : 'service';

            $rows = $this->events->handle($table, $scope)
                ->groupBy(DB::raw('DATE(events.realized_at)'))
                ->get([
                    DB::raw('DATE(events.realized_at) as day'),
                    DB::raw('COALESCE(SUM(events.realized), 0) as total'),
                ]);

            foreach ($rows as $row) {
                $key = (string) $row->day;
                $days[$key] ??= ['date' => $key, 'product' => 0.0, 'service' => 0.0];
                $days[$key][$series] = round((float) $row->total, 2);
            }
        }

        // Client answers (question 7): the products' share of service invoices — without shipping —
        // moves to the products line; the sum of the two lines does not change.
        $moved = $this->events->handle('service_invoices', $scope)
            ->joinSub(ServiceInvoiceLine::productShares(), 'pf', 'pf.invoice_id', '=', 'events.invoice_id')
            ->groupBy(DB::raw('DATE(events.realized_at)'))
            ->get([
                DB::raw('DATE(events.realized_at) as day'),
                DB::raw('COALESCE(SUM((events.realized - events.shipping_share) * pf.product_factor), 0) as total'),
            ]);

        foreach ($moved as $row) {
            $key = (string) $row->day;
            $days[$key] ??= ['date' => $key, 'product' => 0.0, 'service' => 0.0];
            $days[$key]['product'] = round($days[$key]['product'] + (float) $row->total, 2);
            $days[$key]['service'] = round($days[$key]['service'] - (float) $row->total, 2);
        }

        ksort($days);

        return array_values($days);
    }

    /**
     * Task 114 — "busiest sales times": the range's invoices by creation hour (0..23), i.e. the
     * hour the customer came in, not the hour the accountant approved. All invoices except
     * cancelled and returned — an employee's invoice stays "due" until approved, yet it is a real
     * order in that hour.
     *
     * Times are stored in Riyadh time (APP_TIMEZONE since Task 33), so the hour is read as is.
     * Anything before that is stored in UTC and shows three hours early — left as is on purpose.
     *
     * @param  array<string, mixed>  $scope
     * @return array<int, array{hour: int, count: int, total: float}>
     */
    private function hourlySales(array $scope): array
    {
        $hours = array_map(fn (int $h) => ['hour' => $h, 'count' => 0, 'total' => 0.0], range(0, 23));

        foreach (self::TABLES as $table) {
            $hour = DB::getDriverName() === 'sqlite'
                ? "CAST(strftime('%H', {$table}.created_at) AS INTEGER)"
                : "HOUR({$table}.created_at)";

            $rows = DB::table($table)
                ->whereNull($table.'.deleted_at')
                ->whereNotIn($table.'.status', [InvoiceStatusEnum::CANCELLED->value, InvoiceStatusEnum::RETURNED->value])
                ->when($scope['branchId'], fn ($q) => $q->where($table.'.branch_id', $scope['branchId']))
                ->whereBetween($table.'.created_at', [$scope['from'], $scope['to']])
                ->groupBy(DB::raw($hour))
                ->get([DB::raw("{$hour} as h"), DB::raw('COUNT(*) as c'), DB::raw('COALESCE(SUM(total_amount), 0) as total')]);

            foreach ($rows as $row) {
                $hours[(int) $row->h]['count'] += (int) $row->c;
                $hours[(int) $row->h]['total'] = round($hours[(int) $row->h]['total'] + (float) $row->total, 2);
            }
        }

        return $hours;
    }

    /**
     * Top ten services in the range by revenue, from paid service invoices.
     *
     * @param  array<string, mixed>  $scope
     * @return array<int, array{name: string, count: int, total: float}>
     */
    private function topServices(array $scope): array
    {
        return DB::table('service_invoice_lines')
            ->join('service_invoices', 'service_invoices.id', '=', 'service_invoice_lines.invoice_id')
            ->whereNull('service_invoices.deleted_at')
            ->where('service_invoices.status', InvoiceStatusEnum::PAID->value)
            ->where('service_invoices.paid_at', '>=', $scope['from'])
            ->where('service_invoices.paid_at', '<=', $scope['to'])
            ->when($scope['branchId'], fn ($q) => $q->where('service_invoices.branch_id', $scope['branchId']))
            ->groupBy('service_invoice_lines.service_name')
            ->orderByDesc(DB::raw('SUM(service_invoice_lines.subtotal)'))
            ->limit(10)
            ->get([
                'service_invoice_lines.service_name as name',
                DB::raw('COUNT(*) as line_count'),
                DB::raw('COALESCE(SUM(service_invoice_lines.subtotal), 0) as total'),
            ])
            ->map(fn ($row) => [
                'name' => $row->name,
                'count' => (int) $row->line_count,
                'total' => (float) $row->total,
            ])
            ->all();
    }

    /**
     * Top ten employees by net collected revenue, merged across both invoice
     * tables; helpers get their share of a service invoice, as in the sales report.
     *
     * @param  array<string, mixed>  $scope
     * @return array<int, array{name: string, count: int, total: float}>
     */
    private function employeePerformance(array $scope): array
    {
        $employees = [];

        foreach (self::TABLES as $table) {
            $rows = $this->events->perEmployee($table, $scope)
                ->join('users', 'users.id', '=', 'events.user_id')
                ->groupBy('events.user_id', 'users.name')
                ->get([
                    'events.user_id as user_id',
                    'users.name as user_name',
                    DB::raw(self::COUNT_EXPR.' as c'),
                    DB::raw('COALESCE(SUM(events.realized), 0) as total'),
                ]);

            foreach ($rows as $row) {
                $key = (int) $row->user_id;
                $employees[$key] ??= ['name' => $row->user_name, 'count' => 0, 'total' => 0.0];
                $employees[$key]['count'] += (int) $row->c;
                $employees[$key]['total'] = round($employees[$key]['total'] + (float) $row->total, 2);
            }
        }

        usort($employees, fn ($a, $b) => $b['total'] <=> $a['total']);

        return array_slice(array_values($employees), 0, 10);
    }

    /**
     * Net collected revenue per branch for the super-admin comparison chart.
     *
     * @param  array<string, mixed>  $scope
     * @return array<int, array{name: string, count: int, total: float}>
     */
    private function byBranch(array $scope): array
    {
        $branches = [];

        foreach (self::TABLES as $table) {
            $rows = $this->events->handle($table, $scope)
                ->join('branches', 'branches.id', '=', 'events.branch_id')
                ->groupBy('events.branch_id', 'branches.name')
                ->get([
                    'events.branch_id as branch_id',
                    'branches.name as branch_name',
                    DB::raw(self::COUNT_EXPR.' as c'),
                    DB::raw('COALESCE(SUM(events.realized), 0) as total'),
                ]);

            foreach ($rows as $row) {
                $key = (int) $row->branch_id;
                $branches[$key] ??= ['name' => $row->branch_name, 'count' => 0, 'total' => 0.0];
                $branches[$key]['count'] += (int) $row->c;
                $branches[$key]['total'] = round($branches[$key]['total'] + (float) $row->total, 2);
            }
        }

        usort($branches, fn ($a, $b) => $b['total'] <=> $a['total']);

        return array_values($branches);
    }

    /**
     * Active customer count per loyalty tier, in ascending tier order. Tiers
     * reflect current state, so the date range does not apply here.
     *
     * @param  array<string, mixed>  $scope
     * @return array<int, array{tier: string, count: int}>
     */
    private function tierDistribution(array $scope): array
    {
        // The tier is per branch: counted over the customers' branch accounts.
        $counts = DB::table('customer_branch')
            ->join('customers', 'customers.id', '=', 'customer_branch.customer_id')
            ->whereNull('customers.deleted_at')
            ->when($scope['branchId'], fn ($q) => $q->where('customer_branch.branch_id', $scope['branchId']))
            ->groupBy('tier')
            ->select('tier', DB::raw('COUNT(*) as c'))
            ->pluck('c', 'tier');

        return collect(['none', 'bronze', 'silver', 'gold'])
            ->map(fn (string $tier) => ['tier' => $tier, 'count' => (int) ($counts[$tier] ?? 0)])
            ->all();
    }

    /**
     * Loyalty points earned vs redeemed per month across the range, zero-filled
     * so both lines are continuous. Redemptions are stored as negative points
     * and flipped positive for charting. Each transaction carries its branch.
     *
     * @param  array<string, mixed>  $scope
     * @return array<int, array{month: string, earned: int, redeemed: int}>
     */
    private function pointsMonthly(array $scope): array
    {
        $months = [];
        $cursor = $scope['from']->copy()->startOfMonth();
        while ($cursor <= $scope['to']) {
            $months[$cursor->format('Y-m')] = ['month' => $cursor->format('Y-m'), 'earned' => 0, 'redeemed' => 0];
            // Reassign so the loop also terminates if the scope dates ever
            // become CarbonImmutable (the app-wide default via Date::use).
            $cursor = $cursor->addMonth();
        }

        // Grouped per day (portable across MySQL/SQLite), bucketed into months here.
        $rows = DB::table('loyalty_transactions')
            ->when($scope['branchId'], fn ($q) => $q->where('loyalty_transactions.branch_id', $scope['branchId']))
            ->where('loyalty_transactions.created_at', '>=', $scope['from'])
            ->where('loyalty_transactions.created_at', '<=', $scope['to'])
            ->groupBy(DB::raw('DATE(loyalty_transactions.created_at)'))
            ->get([
                DB::raw('DATE(loyalty_transactions.created_at) as day'),
                DB::raw("COALESCE(SUM(CASE WHEN loyalty_transactions.type = 'earn' THEN loyalty_transactions.points ELSE 0 END), 0) as earned"),
                DB::raw("COALESCE(SUM(CASE WHEN loyalty_transactions.type = 'redeem' THEN -loyalty_transactions.points ELSE 0 END), 0) as redeemed"),
            ]);

        foreach ($rows as $row) {
            $key = substr((string) $row->day, 0, 7);
            $months[$key] ??= ['month' => $key, 'earned' => 0, 'redeemed' => 0];
            $months[$key]['earned'] += (int) $row->earned;
            $months[$key]['redeemed'] += (int) $row->redeemed;
        }

        ksort($months);

        return array_values($months);
    }
}
