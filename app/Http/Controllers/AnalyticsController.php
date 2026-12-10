<?php

namespace App\Http\Controllers;

use App\Actions\Report\BuildReportDayRange;
use App\Actions\Report\ResolveReportScope;
use App\Enums\InvoiceStatusEnum;
use App\Http\Requests\Report\AnalyticsFilterRequest;
use App\Models\Branch;
use App\Models\ServiceInvoiceLine;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class AnalyticsController extends Controller
{
    private const TABLES = ['product_invoices', 'service_invoices'];

    /** Beyond this span zero-filling would bloat the payload; only actual days are sent. */
    private const MAX_FILLED_DAYS = BuildReportDayRange::MAX_DAYS;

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
     * Base query for one invoice table with all scope filters applied. Only
     * paid invoices count as realized revenue, dated by paid_at. DB::table()
     * bypasses the SoftDeletes global scope, so deleted rows are excluded here.
     *
     * @param  array<string, mixed>  $scope
     */
    private function baseQuery(string $table, array $scope): Builder
    {
        return DB::table($table)
            ->where($table.'.status', InvoiceStatusEnum::PAID->value)
            ->whereNull($table.'.deleted_at')
            ->when($scope['branchId'], fn ($q) => $q->where($table.'.branch_id', $scope['branchId']))
            ->where($table.'.paid_at', '>=', $scope['from'])
            ->where($table.'.paid_at', '<=', $scope['to']);
    }

    /**
     * Daily paid revenue with product and service series. Days without sales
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

            $rows = $this->baseQuery($table, $scope)
                ->groupBy(DB::raw('DATE(paid_at)'))
                ->get([
                    DB::raw('DATE(paid_at) as day'),
                    DB::raw('COALESCE(SUM(total_amount), 0) as total'),
                ]);

            foreach ($rows as $row) {
                $key = (string) $row->day;
                $days[$key] ??= ['date' => $key, 'product' => 0.0, 'service' => 0.0];
                $days[$key][$series] = (float) $row->total;
            }
        }

        // أجوبة العميل (السؤال 7): حصة المنتجات من فواتير الخدمات — بلا الشحن —
        // تنتقل إلى خط المنتجات؛ مجموع الخطّين لا يتغيّر.
        $moved = $this->baseQuery('service_invoices', $scope)
            ->joinSub(ServiceInvoiceLine::productShares(), 'pf', 'pf.invoice_id', '=', 'service_invoices.id')
            ->groupBy(DB::raw('DATE(paid_at)'))
            ->get([
                DB::raw('DATE(paid_at) as day'),
                DB::raw('COALESCE(SUM((total_amount - shipping_fee) * pf.product_factor), 0) as total'),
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
     * تاسك 114 — «أكثر الأوقات مبيعاً»: فواتير المدى بساعة إنشائها (0..23)، أي
     * ساعة حضور العميل لا ساعة اعتماد المحاسب. كل الفواتير عدا الملغاة والمرتجعة
     * — فاتورة الموظف تبقى «مستحقة» حتى تُعتمد، وهي طلبٌ حقيقي في تلك الساعة.
     *
     * الأوقات مخزَّنةٌ بتوقيت الرياض (APP_TIMEZONE منذ تاسك 33)، فالساعة تُقرأ
     * كما هي. ما سبق ذلك مخزَّنٌ UTC ويظهر مبكِّراً ثلاث ساعات — تُرك عمداً.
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
     * Top ten employees by paid revenue, merged across both invoice tables.
     *
     * @param  array<string, mixed>  $scope
     * @return array<int, array{name: string, count: int, total: float}>
     */
    private function employeePerformance(array $scope): array
    {
        $employees = [];

        foreach (self::TABLES as $table) {
            $rows = $this->baseQuery($table, $scope)
                ->join('users', 'users.id', '=', $table.'.user_id')
                ->groupBy($table.'.user_id', 'users.name')
                ->get([
                    $table.'.user_id as user_id',
                    'users.name as user_name',
                    DB::raw('COUNT(*) as c'),
                    DB::raw('COALESCE(SUM('.$table.'.total_amount), 0) as total'),
                ]);

            foreach ($rows as $row) {
                $key = (int) $row->user_id;
                $employees[$key] ??= ['name' => $row->user_name, 'count' => 0, 'total' => 0.0];
                $employees[$key]['count'] += (int) $row->c;
                $employees[$key]['total'] += (float) $row->total;
            }
        }

        usort($employees, fn ($a, $b) => $b['total'] <=> $a['total']);

        return array_slice(array_values($employees), 0, 10);
    }

    /**
     * Paid revenue per branch for the super-admin comparison chart.
     *
     * @param  array<string, mixed>  $scope
     * @return array<int, array{name: string, count: int, total: float}>
     */
    private function byBranch(array $scope): array
    {
        $branches = [];

        foreach (self::TABLES as $table) {
            $rows = $this->baseQuery($table, $scope)
                ->join('branches', 'branches.id', '=', $table.'.branch_id')
                ->groupBy($table.'.branch_id', 'branches.name')
                ->get([
                    $table.'.branch_id as branch_id',
                    'branches.name as branch_name',
                    DB::raw('COUNT(*) as c'),
                    DB::raw('COALESCE(SUM('.$table.'.total_amount), 0) as total'),
                ]);

            foreach ($rows as $row) {
                $key = (int) $row->branch_id;
                $branches[$key] ??= ['name' => $row->branch_name, 'count' => 0, 'total' => 0.0];
                $branches[$key]['count'] += (int) $row->c;
                $branches[$key]['total'] += (float) $row->total;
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
        // المستوى لكل فرع: يُعدّ على حسابات العملاء في الفروع.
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
