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
use App\Models\ProductInvoice;
use App\Models\ServiceInvoice;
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

        // تاسك 125: ولا لوحة لمراجع الحسابات — شاشاته المبيعات والتقارير.
        if ($role === Roles::AUDITOR) {
            return redirect()->route('reports.sales');
        }

        $isSuper = $role?->isSuperAdmin() ?? false;
        $isAdmin = $isSuper || $role === Roles::BRANCH_ADMIN;
        $isAccountant = $role === Roles::ACCOUNTANT;
        $isEmployee = $role?->isEmployee() ?? false;

        // Super-admin sees every branch, or those he picks (تاسك 128); everyone
        // else is pinned to their own — ResolveReportScope folds both rules.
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
            'paymentMethods' => $isEmployee ? null : $this->paymentMethods($branchIds, $userId, $windowStart),
            'topServices' => $this->topServices($branchIds, $userId, $windowStart),
            'recentInvoices' => $this->recentInvoices($branchIds, $userId),
            'incentive' => $isEmployee ? $this->incentive($user->id) : null,
            // الخصومات تُعرض للموظف دائماً ولو كانت صفراً: الغرض ألّا يفاجئه الحسم
            // في كشف الراتب، وكارتٌ يختفي عند الصفر لا يُطمئن أحداً.
            'deductions' => $isEmployee ? $this->deductions($user->id) : null,
            'scope' => [
                'isSuper' => $isSuper,
                'isEmployee' => $isEmployee,
                'userName' => $user->name,
                'trendDays' => self::TREND_DAYS,
            ],
            // تاسك 128: فلتر الفروع للسوبر أدمن وحده — قائمةٌ مفصولةٌ بفواصل.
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
     * تاسك 202 — أحداث التحصيل (CollectionEvents) لجدول فواتير في نافذة: كل
     * دفعة بقدرها يوم قبضها، والمرتجع سالباً يوم تسجيله. للموظف نصيبه منها
     * بعد توزيع حصص المساعدين (تاسك 204).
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

        // أجوبة العميل (السؤال 7): حصة المنتجات من فواتير الخدمات — بلا الشحن —
        // تنتقل إلى خط المنتجات؛ مجموع الخطّين لا يتغيّر.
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
     * Paid revenue per payment method over the window, merged across both
     * tables.
     *
     * تاسك 117 — تُعدّ **أحداث التحصيل** لا رؤوس الفواتير، كما يفعل تقرير
     * المبيعات: الفاتورة المسدَّدة بعربون ودفعات تبلغ `paid` وطريقةُ كل دفعة على
     * صفّها في `invoice_payments`، ورأسها `payment_method_id = null` — فالضمُّ
     * على الرأس وحده كان يُسقط ذلك المال كلَّه في «غير محدد».
     *
     * وما بقي بلا طريقة بعد ذلك فواتيرُ قديمة سابقة لإلزام طريقة الدفع (تاسك 59):
     * تبقى شريحتها ظاهرةً موسومةً — حذف إيرادٍ حقيقي من رسمٍ أسوأ من إظهاره.
     *
     * @return array<int, array{name: string, total: float}>
     */
    private function paymentMethods(array $branchIds, ?int $userId, Carbon $windowStart): array
    {
        $methods = [];

        foreach (self::TABLES as $table) {
            $morphClass = $table === 'product_invoices' ? ProductInvoice::class : ServiceInvoice::class;

            // أ. دفعةٌ مسجَّلة (عربون أو قسط): طريقتها هي طريقتها، وإلا فطريقة الرأس.
            $payments = $this->scoped($table, $branchIds, $userId)
                ->join('invoice_payments as p', function ($join) use ($table, $morphClass) {
                    $join->on('p.invoice_id', '=', $table.'.id')
                        ->where('p.invoice_type', '=', $morphClass);
                })
                ->where($table.'.status', InvoiceStatusEnum::PAID->value)
                ->where('p.paid_at', '>=', $windowStart)
                ->leftJoin('payment_methods', 'payment_methods.id', '=', DB::raw('COALESCE(p.payment_method_id, '.$table.'.payment_method_id)'))
                ->groupBy('payment_methods.name')
                ->get([
                    'payment_methods.name as name',
                    DB::raw('COALESCE(SUM(p.amount), 0) as total'),
                ]);

            // ب. فاتورةٌ بلا دفعات — سُدّدت دفعةً واحدة على الصندوق: حدثٌ واحد
            //    بكامل مبلغها وطريقة رأسها، كما كان الرسم يعدّها.
            $direct = $this->scoped($table, $branchIds, $userId)
                ->where($table.'.status', InvoiceStatusEnum::PAID->value)
                ->where($table.'.paid_at', '>=', $windowStart)
                ->whereNotExists(fn ($q) => $q->from('invoice_payments as p')
                    ->where('p.invoice_type', $morphClass)
                    ->whereColumn('p.invoice_id', $table.'.id'))
                ->leftJoin('payment_methods', 'payment_methods.id', '=', $table.'.payment_method_id')
                ->groupBy('payment_methods.name')
                ->get([
                    'payment_methods.name as name',
                    DB::raw('COALESCE(SUM('.$table.'.total_amount), 0) as total'),
                ]);

            foreach ($payments->concat($direct) as $row) {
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
     * ما حُسم على الموظف هذا الشهر، ومجمله، وآخر سببٍ حُسم لأجله.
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
