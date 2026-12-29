<?php

namespace App\Http\Controllers;

use App\Actions\Report\CollectionEvents;
use App\Actions\Report\ResolveReportScope;
use App\Enums\InvoiceStatusEnum;
use App\Enums\Roles;
use App\Models\Branch;
use App\Models\EmployeeDeduction;
use App\Models\IncentivePlan;
use App\Models\Product;
use App\Models\ServiceInvoiceLine;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __construct(private readonly CollectionEvents $events) {}

    private const TABLES = ['product_invoices', 'service_invoices'];

    /** Days shown in the revenue trend and the rolling chart window. */
    private const TREND_DAYS = 30;

    public function index(Request $request, ResolveReportScope $resolveScope): Response|RedirectResponse
    {
        $user = $request->user();
        $role = $user->roleName;

        // Agents have their own portal; the dashboard has nothing for them.
        if ($role === Roles::AGENT) {
            return redirect()->route('agent-portal.index');
        }

        // Task 125: no dashboard for the auditor either — their screens are sales and reports.
        if ($role === Roles::AUDITOR) {
            return redirect()->route('reports.sales');
        }

        // Task 312: nor for the products manager.
        if ($role === Roles::PRODUCTS_MANAGER) {
            return redirect()->route('inventory.products.index');
        }

        $isSuper = $role?->isSuperAdmin() ?? false;
        $isAdmin = $isSuper || $role === Roles::BRANCH_ADMIN;
        $isAccountant = $role === Roles::ACCOUNTANT;
        $isEmployee = $role?->isEmployee() ?? false;

        // Super-admin sees every branch, or those he picks (Task 128); everyone else is pinned to
        // their own — ResolveReportScope folds both rules.
        $branchIds = $resolveScope->handle($request)['branchIds'];
        // Employees only ever see their own sales, dues and commissions.
        $userId = $isEmployee ? $user->id : null;

        $today = Carbon::today();
        $monthStart = Carbon::now()->startOfMonth();
        $windowStart = $today->copy()->subDays(self::TREND_DAYS - 1)->startOfDay();

        $trend = $this->revenueTrend($branchIds, $userId, $windowStart);

        return Inertia::render('dashboard', [
            'kpis' => [
                'todaySales' => $isAdmin || $isAccountant
                    ? $this->salesBetween($branchIds, $userId, $today->copy()->startOfDay(), $today->copy()->endOfDay())
                    : null,
                'monthSales' => $this->salesBetween($branchIds, $userId, $monthStart, Carbon::now()),
                'outstandingDue' => $isAdmin || $isAccountant ? $this->outstandingDue($branchIds, $userId) : null,
                'pendingCommissions' => $isAdmin || $isEmployee ? $this->pendingCommissions($branchIds, $userId) : null,
                // Inventory is a manager concern; hidden for accountants/employees.
                'lowStockCount' => $isAdmin ? $this->lowStockCount($branchIds) : null,
            ],
            // Charts. Everyone gets a trend and their top services; the type and
            // payment-method breakdowns are for managers and accountants only.
            'revenueTrend' => $trend,
            'salesByType' => $isEmployee ? null : [
                'product' => array_sum(array_column($trend, 'product')),
                'service' => array_sum(array_column($trend, 'service')),
            ],
            'paymentMethods' => $isEmployee ? null : $this->paymentMethods($branchIds, $windowStart),
            'topServices' => $this->topServices($branchIds, $userId, $windowStart),
            'recentInvoices' => $this->recentInvoices($branchIds, $userId),
            'incentive' => $isEmployee ? $this->incentive($user->id) : null,
            // Deductions are always shown to the employee even when zero: the point is that a
            // deduction does not surprise them on the payslip, and a card that disappears at zero
            // reassures no one.
            'deductions' => $isEmployee ? $this->deductions($user->id) : null,
            'scope' => [
                'isSuper' => $isSuper,
                'isEmployee' => $isEmployee,
                'userName' => $user->name,
                'trendDays' => self::TREND_DAYS,
            ],
            // Task 128: the branch filter is for the super admin only — a comma-separated list.
            'branches' => $isSuper ? Branch::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']) : [],
            'filters' => ['branch' => $isSuper && $branchIds ? implode(',', $branchIds) : null],
        ]);
    }

    /**
     * Base query for one invoice table, scoped to branch/user. DB::table()
     * bypasses the SoftDeletes global scope, so deleted rows are excluded here.
     */
    private function scoped(string $table, array $branchIds, ?int $userId): Builder
    {
        return DB::table($table)
            ->whereNull($table.'.deleted_at')
            ->when($branchIds, fn ($q) => $q->whereIn($table.'.branch_id', $branchIds))
            ->when($userId, fn ($q) => $q->where($table.'.user_id', $userId));
    }

    /**
     * Task 202 — collection events (CollectionEvents) for an invoice table within a window: each
     * payment for its value on the day received, and a refund negative on the day recorded. The
     * employee gets their part after the helpers' shares are distributed (Task 204).
     */
    private function salesEvents(string $table, array $branchIds, ?int $userId, Carbon $from, ?Carbon $to = null): Builder
    {
        $scope = ['branchIds' => $branchIds, 'from' => $from, 'to' => $to];

        return $this->events->perEmployee($table, $scope)
            ->when($userId, fn ($q) => $q->where('events.user_id', $userId));
    }

    /** Collected sales across both tables within a window, net of refunds. */
    private function salesBetween(array $branchIds, ?int $userId, Carbon $from, Carbon $to): float
    {
        $total = 0.0;

        foreach (self::TABLES as $table) {
            $total += (float) $this->salesEvents($table, $branchIds, $userId, $from, $to)->sum('events.realized');
        }

        return round($total, 2);
    }

    /**
     * Daily collected sales for the last TREND_DAYS days, one point per day
     * with product and service series. Missing days are filled with zero so
     * the line is continuous.
     *
     * @return array<int, array{date: string, product: float, service: float}>
     */
    private function revenueTrend(array $branchIds, ?int $userId, Carbon $windowStart): array
    {
        $days = [];
        for ($i = 0; $i < self::TREND_DAYS; $i++) {
            $key = $windowStart->copy()->addDays($i)->toDateString();
            $days[$key] = ['date' => $key, 'product' => 0.0, 'service' => 0.0];
        }

        foreach (self::TABLES as $table) {
            $series = $table === 'product_invoices' ? 'product' : 'service';

            $rows = $this->salesEvents($table, $branchIds, $userId, $windowStart)
                ->groupBy(DB::raw('DATE(events.realized_at)'))
                ->get([
                    DB::raw('DATE(events.realized_at) as day'),
                    DB::raw('COALESCE(SUM(events.realized), 0) as total'),
                ]);

            foreach ($rows as $row) {
                $key = (string) $row->day;
                if (isset($days[$key])) {
                    $days[$key][$series] = round((float) $row->total, 2);
                }
            }
        }

        // Client answers (question 7): the products' share of service invoices — without shipping —
        // moves to the products line; the sum of the two lines does not change.
        $moved = $this->salesEvents('service_invoices', $branchIds, $userId, $windowStart)
            ->joinSub(ServiceInvoiceLine::productShares(), 'pf', 'pf.invoice_id', '=', 'events.invoice_id')
            ->groupBy(DB::raw('DATE(events.realized_at)'))
            ->get([
                DB::raw('DATE(events.realized_at) as day'),
                DB::raw('COALESCE(SUM((events.realized - events.shipping_share) * pf.product_factor), 0) as total'),
            ]);

        foreach ($moved as $row) {
            $key = (string) $row->day;
            if (isset($days[$key])) {
                $days[$key]['product'] = round($days[$key]['product'] + (float) $row->total, 2);
                $days[$key]['service'] = round($days[$key]['service'] - (float) $row->total, 2);
            }
        }

        return array_values($days);
    }

    /**
     * Net collected revenue per payment method over the window, merged across both tables.
     *
     * Tasks 117/283 — collection events, not invoice headers: each payment's method is on its row,
     * and a refund is negative by its refund method on the day recorded. So the chart's sum = the
     * range's sales (salesBetween).
     *
     * What still has no method after that are old invoices from before the payment method became
     * mandatory (Task 59): their slice stays visible and labelled — dropping real revenue from a
     * chart is worse than showing it.
     *
     * @return array<int, array{name: string, total: float}>
     */
    private function paymentMethods(array $branchIds, Carbon $windowStart): array
    {
        $methods = [];

        foreach (self::TABLES as $table) {
            $rows = $this->events->handle($table, ['branchIds' => $branchIds, 'from' => $windowStart, 'to' => null])
                ->leftJoin('payment_methods', 'payment_methods.id', '=', 'events.payment_method_id')
                ->groupBy('payment_methods.name')
                ->get([
                    'payment_methods.name as name',
                    DB::raw('COALESCE(SUM(events.realized), 0) as total'),
                ]);

            foreach ($rows as $row) {
                $name = $row->name ?? 'غير محدد (فواتير قديمة)';
                $methods[$name] = ($methods[$name] ?? 0.0) + (float) $row->total;
            }
        }

        $out = [];
        foreach ($methods as $name => $total) {
            $out[] = ['name' => $name, 'total' => round($total, 2)];
        }
        usort($out, fn ($a, $b) => $b['total'] <=> $a['total']);

        return $out;
    }

    /** Total value of unpaid (due) invoices. */
    private function outstandingDue(array $branchIds, ?int $userId): float
    {
        $total = 0.0;

        foreach (self::TABLES as $table) {
            $total += (float) $this->scoped($table, $branchIds, $userId)
                ->where('status', InvoiceStatusEnum::DUE->value)
                ->sum('total_amount');
        }

        return $total;
    }

    /** Unpaid commission owed, from the immutable ledger. */
    private function pendingCommissions(array $branchIds, ?int $userId): float
    {
        return (float) DB::table('commission_ledger')
            ->whereNull('paid_at')
            ->when($branchIds, fn ($q) => $q->whereIn('branch_id', $branchIds))
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->sum('amount');
    }

    /** Active products at or below their minimum stock level. */
    private function lowStockCount(array $branchIds): int
    {
        return Product::query()
            ->when($branchIds, fn ($q) => $q->whereIn('branch_id', $branchIds))
            ->whereColumn('current_stock', '<=', 'min_stock_level')
            ->where('is_active', true)
            ->count();
    }

    /**
     * The employee's active incentive plan for the current month, if any.
     *
     * @return array{target: float, achieved: float, pct: float, bonus: float, status: string}|null
     */
    private function incentive(int $userId): ?array
    {
        $plan = IncentivePlan::query()
            ->where('user_id', $userId)
            ->where('period_month', Carbon::now()->month)
            ->where('period_year', Carbon::now()->year)
            ->first();

        if (! $plan) {
            return null;
        }

        $target = (float) $plan->target_amount;
        $achieved = (float) $plan->achieved_amount;

        return [
            'target' => $target,
            'achieved' => $achieved,
            'pct' => $target > 0 ? min(100, round($achieved / $target * 100, 1)) : 0.0,
            'bonus' => $plan->bonusAmount(),
            'status' => $plan->status->value,
        ];
    }

    /**
     * What was deducted from the employee this month, overall, and the last reason for a deduction.
     *
     * @return array{monthTotal: float, monthCount: int, total: float, lastReason: ?string, lastDate: ?string}
     */
    private function deductions(int $userId): array
    {
        $monthStart = Carbon::now()->startOfMonth();
        $monthEnd = Carbon::now()->endOfMonth();

        $month = EmployeeDeduction::query()
            ->where('user_id', $userId)
            ->deductedBetween($monthStart, $monthEnd);

        $latest = EmployeeDeduction::query()
            ->where('user_id', $userId)
            ->latest('deducted_at')
            ->first();

        return [
            'monthTotal' => round((float) (clone $month)->sum('amount'), 2),
            'monthCount' => (clone $month)->count(),
            'total' => round((float) EmployeeDeduction::query()->where('user_id', $userId)->sum('amount'), 2),
            'lastReason' => $latest?->reasonLabel(),
            'lastDate' => $latest?->deducted_at?->toDateString(),
        ];
    }

    /**
     * Five most-recent invoices across both tables, merged and sorted by
     * creation time.
     *
     * @return array<int, array<string, mixed>>
     */
    private function recentInvoices(array $branchIds, ?int $userId): array
    {
        $rows = collect();

        foreach (self::TABLES as $table) {
            $type = $table === 'product_invoices' ? 'product' : 'service';

            $records = $this->scoped($table, $branchIds, $userId)
                ->leftJoin('customers', 'customers.id', '=', $table.'.customer_id')
                ->orderByDesc($table.'.created_at')
                ->limit(5)
                ->get([
                    $table.'.id as id',
                    $table.'.invoice_number as invoice_number',
                    $table.'.total_amount as total_amount',
                    $table.'.status as status',
                    $table.'.created_at as created_at',
                    'customers.full_name as customer_name',
                ]);

            foreach ($records as $r) {
                $rows->push([
                    'id' => (int) $r->id,
                    'type' => $type,
                    'invoiceNumber' => $r->invoice_number,
                    'customerName' => $r->customer_name,
                    'total' => (float) $r->total_amount,
                    'status' => $r->status,
                    'createdAt' => $r->created_at ? Carbon::parse($r->created_at)->toIso8601String() : null,
                ]);
            }
        }

        return $rows->sortByDesc('createdAt')->take(5)->values()->all();
    }

    /**
     * Top five services in the window by revenue, from paid service invoices.
     *
     * @return array<int, array<string, mixed>>
     */
    private function topServices(array $branchIds, ?int $userId, Carbon $windowStart): array
    {
        return DB::table('service_invoice_lines')
            ->join('service_invoices', 'service_invoices.id', '=', 'service_invoice_lines.invoice_id')
            ->whereNull('service_invoices.deleted_at')
            ->where('service_invoices.status', InvoiceStatusEnum::PAID->value)
            ->where('service_invoices.paid_at', '>=', $windowStart)
            ->when($branchIds, fn ($q) => $q->whereIn('service_invoices.branch_id', $branchIds))
            ->when($userId, fn ($q) => $q->where('service_invoices.user_id', $userId))
            ->groupBy('service_invoice_lines.service_name')
            ->orderByDesc(DB::raw('SUM(service_invoice_lines.subtotal)'))
            ->limit(5)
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
}
