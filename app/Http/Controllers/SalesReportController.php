<?php

namespace App\Http\Controllers;

use App\Actions\Report\BuildReportDayRange;
use App\Actions\Report\CollectionEvents;
use App\Actions\Report\ResolveReportScope;
use App\Enums\ExpenseSourceEnum;
use App\Exports\SalesReportExport;
use App\Http\Requests\Report\SalesReportFilterRequest;
use App\Models\AccountReconciliation;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\Expense;
use App\Models\InvoicePayment;
use App\Models\PaymentMethod;
use App\Models\ServiceInvoiceLine;
use App\Support\MediaZip;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Realized-revenue sales report (M17).
 *
 * The unit of aggregation is a *collection event*, not an invoice: an invoice settled by a deposit
 * plus later payments contributes one row per recorded payment, each landing on the day the money
 * actually came in. An invoice settled outright at the till carries no payment rows at all, so it
 * contributes a single event worth its whole total, dated by paid_at — which is exactly what this
 * report has always counted.
 *
 * Every invoice-level figure (subtotal, discounts, VAT) is prorated by the share of the total that
 * the payment represents, so the identity `subtotal − discounts + VAT = total` still holds on
 * partial collections. For a fully collected invoice the share is 1 and nothing changes.
 *
 * A refund is a negative collection event in the same manner: money that went out, dated on the day
 * it left, with its figures distributed by its share of the invoice. So the revenue shown is net of
 * refunds, with their total shown beside it. Task 172: a fully returned invoice behaves exactly
 * like a partial one — its sale stays on its collection day, and its refund is subtracted on the
 * return day. It used to drop out by its `returned` status, so its sale vanished from its original
 * day and nothing was subtracted on the return day.
 */
class SalesReportController extends Controller
{
    public function __construct(
        private readonly BuildReportDayRange $dayRange,
        private readonly CollectionEvents $events,
    ) {}

    public function index(SalesReportFilterRequest $request, ResolveReportScope $resolveScope): Response
    {
        $scope = $resolveScope->handle($request);
        $type = $request->input('type', 'all');
        $byType = $this->byType($scope, $type);
        $byDay = $this->byDay($scope, $type);

        return Inertia::render('reports/sales/index', [
            'totals' => $this->totals($byType, $byDay),
            'byType' => $byType,
            'byDay' => $byDay,
            'byEmployee' => $this->byEmployee($scope, $type),
            'byPaymentMethod' => $this->withTransferExpenses($this->byPaymentMethod($scope, $type), $scope),
            // Task 178: the collection events under each method, deferred — loaded on expanding,
            // not with the page.
            'methodInvoices' => Inertia::defer(fn () => $this->detailInvoices($scope, $type)->groupBy('methodId')),
            'byBranch' => $scope['isSuper'] ? $this->byBranch($scope, $type) : [],
            'filters' => [
                'from' => $scope['from']?->toDateString(),
                'to' => $scope['to']?->toDateString(),
                // Task 124: a comma-separated list, as FilterMultiSelect sends it.
                'branch' => $scope['isSuper'] && $scope['branchIds'] ? implode(',', $scope['branchIds']) : null,
                'type' => $type,
            ],
            // The "cleared" value of the date fields — the report opens on today,
            // so the client treats today as the default and not as a live filter.
            'defaultDate' => Carbon::today()->toDateString(),
            'branches' => $scope['isSuper']
                ? Branch::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                : [],
            'isSuperAdmin' => $scope['isSuper'],
            'settlement' => $this->settlement($scope),
        ]);
    }

    /**
     * Task 121 — the system figures for reconciling one day and branch: the very figures this
     * report shows for that day, not a second query that could diverge.
     *
     * ponytail: a controller called as a service; move the queries into an Action when a third
     * caller needs them.
     *
     * @return array{systemNet: float, cashExpenses: float, methods: array<int, array<string, mixed>>}
     */
    public function reconciliationFigures(int $branchId, string $date): array
    {
        $scope = [
            'isSuper' => false,
            'branchId' => $branchId,
            'branchIds' => [$branchId],
            'from' => Carbon::parse($date)->startOfDay(),
            'to' => Carbon::parse($date)->endOfDay(),
        ];
        $totals = $this->totals($this->byType($scope, 'all'), $this->byDay($scope, 'all'));

        return [
            'systemNet' => $totals['totalAfterCashExpenses'],
            'cashExpenses' => $totals['cashExpenses'],
            'methods' => $this->byPaymentMethod($scope, 'all'),
        ];
    }

    /**
     * Task 122 — the network balance file: for reconciling one day and branch, so it shows when the
     * report covers a single day of a single branch, otherwise null (there is no telling which day
     * it is uploaded for).
     *
     * @param  array<string, mixed>  $scope
     * @return array{branchId: int, date: string, file: array{name: string, uploadedAt: string, url: string}|null}|null
     */
    private function settlement(array $scope): ?array
    {
        if ($scope['branchId'] === null || ! $scope['from']->isSameDay($scope['to'])) {
            return null;
        }

        $date = $scope['from']->toDateString();
        $reconciliation = AccountReconciliation::query()
            ->where('branch_id', $scope['branchId'])
            ->where('date', $date)
            ->first();
        $media = $reconciliation?->settlementFile();

        return [
            'branchId' => $scope['branchId'],
            'date' => $date,
            'file' => $media ? [
                'name' => $media->file_name,
                'uploadedAt' => $media->created_at->toIso8601String(),
                'url' => route('reports.sales.settlement-file.show', $reconciliation),
            ] : null,
        ];
    }

    public function export(SalesReportFilterRequest $request, ResolveReportScope $resolveScope): BinaryFileResponse|HttpResponse
    {
        $scope = $resolveScope->handle($request);
        $type = $request->input('type', 'all');

        return Excel::download(
            new SalesReportExport($this->detailInvoices($scope, $type), $this->byDay($scope, $type)),
            'sales-report-'.now()->format('Y-m-d').'.xlsx',
        );
    }

    /**
     * Task 106 — the receipts of the range's collection events, in one ZIP file.
     *
     * The very events the report counts (baseQuery) without refunds, each under its own method — so
     * the file matches the "by payment method" row. A payment carries its receipt, and an invoice
     * paid in one go carries it on itself.
     */
    public function receipts(SalesReportFilterRequest $request, ResolveReportScope $resolveScope): BinaryFileResponse|RedirectResponse
    {
        $scope = $resolveScope->handle($request);
        $methodId = $request->integer('payment_method');
        $files = [];

        foreach ($this->tablesForType($request->input('type', 'all')) as $table) {
            $events = $this->events->handle($table, $scope)
                ->where('events.realized', '>', 0)
                ->when($methodId, fn ($q) => $q->where('events.payment_method_id', $methodId))
                ->leftJoin('payment_methods', 'payment_methods.id', '=', 'events.payment_method_id')
                ->get(['events.invoice_id', 'events.payment_id', 'events.invoice_number', 'events.realized_at', 'payment_methods.name as method_name']);

            $invoices = CollectionEvents::morphClassFor($table)::with(['media', 'customer'])
                ->findMany($events->pluck('invoice_id')->unique())->keyBy('id');
            $payments = InvoicePayment::with('media')
                ->findMany($events->pluck('payment_id')->filter())->keyBy('id');

            foreach ($events as $e) {
                $invoice = $invoices[$e->invoice_id];
                $name = implode(' - ', [
                    $e->invoice_number,
                    $invoice->customer?->full_name ?? 'عميل نقدي',
                    $e->method_name ?? 'غير محدد',
                    Carbon::parse($e->realized_at)->format('Y-m-d'),
                ]);

                // Task 229: all of the event's receipts — MediaZip numbers repeated names.
                foreach (($e->payment_id ? $payments[$e->payment_id] : $invoice)->getMedia(InvoicePayment::RECEIPT_COLLECTION) as $media) {
                    if (is_file($media->getPath())) {
                        $files[] = [$media, $name];
                    }
                }
            }
        }

        if ($files === []) {
            return back()->with('error', 'لا توجد إيصالات في هذه الفترة');
        }

        return MediaZip::download($files, "إيصالات-{$scope['from']->toDateString()}-{$scope['to']->toDateString()}.zip");
    }

    /**
     * Tables to aggregate for the requested invoice type.
     *
     * @return array<int, string>
     */
    private function tablesForType(string $type): array
    {
        return match ($type) {
            'product' => ['product_invoices'],
            'service' => ['service_invoices'],
            default => ['product_invoices', 'service_invoices'],
        };
    }

    /**
     * The invoice count: each counted once even if it spans several collection events, and refunds
     * are not counted — otherwise the refund of an invoice sold in an earlier period would add an
     * invoice that was not sold in the refund's period.
     */
    private const COUNT_EXPR = 'COUNT(DISTINCT CASE WHEN events.realized > 0 THEN events.invoice_id END)';

    /**
     * The total refunded to customers, positive, full refunds included — like the daily report's
     * column.
     */
    private const REFUNDS_EXPR = 'COALESCE(SUM(events.refunded), 0)';

    /**
     * The aggregate columns every breakdown selects — an invoice may span
     * several collection events, so it is counted once, distinctly.
     *
     * @return array<int, mixed>
     */
    private function sumColumns(): array
    {
        return [
            DB::raw(self::COUNT_EXPR.' as c'),
            DB::raw('COALESCE(SUM(events.subtotal_share), 0) as subtotal'),
            DB::raw('COALESCE(SUM(events.discounts_share), 0) as discounts'),
            DB::raw('COALESCE(SUM(events.vat_share), 0) as vat'),
            // Task 93: the shipping total on its own so it is not read as service revenue. Added
            // here once, and every breakdown of the report inherits it.
            DB::raw('COALESCE(SUM(events.shipping_share), 0) as shipping'),
            DB::raw('COALESCE(SUM(events.realized), 0) as total'),
            DB::raw(self::REFUNDS_EXPR.' as refunds'),
        ];
    }

    /**
     * Grand totals across both invoice tables — summed from byType and byDay
     * rather than re-querying: they already ran the same aggregates.
     *
     * The invoice count comes from byType, not byDay: an invoice collected over
     * several days is one invoice per table but one per day.
     *
     * @param  array<int, array<string, mixed>>  $byType
     * @param  array<int, array<string, mixed>>  $byDay
     * @return array<string, float|int>
     */
    private function totals(array $byType, array $byDay): array
    {
        $sum = fn (array $rows, string $key) => array_sum(array_column($rows, $key));

        // Task 97: expenses are subtracted from **cash alone** — what actually entered the drawer —
        // not from everything collected (Task 87 used to subtract them from network and transfers
        // too). Task 110: and of the expenses, only those paid from the drawer; a bank transfer
        // does not touch cash.
        $expenses = round($sum($byDay, 'expenses'), 2);
        $cashExpenses = round($sum($byDay, 'cashExpenses'), 2);
        $cash = round($sum($byDay, 'cash'), 2);
        $total = (float) $sum($byType, 'total');
        $transferExpenses = round($expenses - $cashExpenses, 2);

        return [
            // A mixed invoice is counted in both type rows; the total counts it once.
            'invoiceCount' => (int) $sum($byType, 'invoices'),
            'subtotal' => (float) $sum($byType, 'subtotal'),
            'discounts' => (float) $sum($byType, 'discounts'),
            'vat' => (float) $sum($byType, 'vat'),
            // Task 93: the shipping total on its own — inside `total` as the customer pays it, and
            // shown beside it so it is not read as service revenue.
            'shipping' => round($sum($byType, 'shipping'), 2),
            'refunds' => (float) $sum($byType, 'refunds'),
            'total' => $total,
            'cash' => $cash,
            'expenses' => $expenses,
            'cashExpenses' => $cashExpenses,
            'cashRemaining' => round($cash - $cashExpenses, 2),
            'net' => round($total - $expenses, 2),
            // Task 119: each is the overall total (all methods) minus one kind of expense —
            // literally the client's example (480 − 30 = 450, 480 − 20 = 460).
            'transferExpenses' => $transferExpenses,
            'totalAfterCashExpenses' => round($total - $cashExpenses, 2),
            'totalAfterTransferExpenses' => round($total - $transferExpenses, 2),
        ];
    }

    /**
     * One row per invoice type (product / service).
     *
     * Client answers (question 7): the products' share of service invoices ({@see
     * ServiceInvoiceLine::productShares()}) moves to the products row, and shipping stays with
     * services. The services row is the remainder by subtraction, so no total changes by a halala.
     * A mixed invoice is counted in both rows, and `invoices` is what enters the overall count.
     *
     * @param  array<string, mixed>  $scope
     * @return array<int, array<string, mixed>>
     */
    private function byType(array $scope, string $type): array
    {
        $fields = ['subtotal', 'discounts', 'vat', 'shipping', 'refunds', 'total'];
        $empty = fn (string $key, string $label) => ['type' => $key, 'label' => $label, 'count' => 0, 'invoices' => 0, ...array_fill_keys($fields, 0.0)];
        $rows = ['product' => $empty('product', 'منتجات'), 'service' => $empty('service', 'خدمات')];

        foreach ($this->tablesForType($type) as $table) {
            $key = $table === 'product_invoices' ? 'product' : 'service';
            $row = $this->events->handle($table, $scope)->first($this->sumColumns());

            $rows[$key]['count'] += (int) $row->c;
            $rows[$key]['invoices'] += (int) $row->c;
            foreach ($fields as $field) {
                $rows[$key][$field] = round($rows[$key][$field] + (float) $row->{$field}, 2);
            }
        }

        if (in_array('service_invoices', $this->tablesForType($type), true)) {
            $part = $this->events->handle('service_invoices', $scope)
                ->leftJoinSub(ServiceInvoiceLine::productShares(), 'pf', 'pf.invoice_id', '=', 'events.invoice_id')
                ->first([
                    DB::raw('COUNT(DISTINCT CASE WHEN events.realized > 0 AND COALESCE(pf.product_factor, 0) > 0 THEN events.invoice_id END) as with_products'),
                    DB::raw('COUNT(DISTINCT CASE WHEN events.realized > 0 AND COALESCE(pf.product_factor, 0) < 1 THEN events.invoice_id END) as with_services'),
                    DB::raw('COALESCE(SUM(events.subtotal_share * COALESCE(pf.product_factor, 0)), 0) as subtotal'),
                    DB::raw('COALESCE(SUM(events.discounts_share * COALESCE(pf.product_factor, 0)), 0) as discounts'),
                    DB::raw('COALESCE(SUM(events.vat_share * COALESCE(pf.product_factor, 0)), 0) as vat'),
                    DB::raw('COALESCE(SUM(events.refunded * COALESCE(pf.product_factor, 0)), 0) as refunds'),
                    DB::raw('COALESCE(SUM((events.realized - events.shipping_share) * COALESCE(pf.product_factor, 0)), 0) as total'),
                ]);

            $rows['product']['count'] += (int) $part->with_products;
            $rows['service']['count'] = (int) $part->with_services;
            foreach (['subtotal', 'discounts', 'vat', 'refunds', 'total'] as $field) {
                $moved = round((float) $part->{$field}, 2);
                $rows['product'][$field] = round($rows['product'][$field] + $moved, 2);
                $rows['service'][$field] = round($rows['service'][$field] - $moved, 2);
            }
        }

        // A row nothing entered and whose table was not requested is not shown (the "products"
        // filter does not show services).
        return array_values(array_filter($rows, fn (array $row) => $row['count'] > 0
            || in_array($row['type'] === 'product' ? 'product_invoices' : 'service_invoices', $this->tablesForType($type), true)));
    }

    /**
     * Daily revenue trend, merged across both tables and sorted chronologically.
     * Every day of the filtered range is listed, quiet ones included, so a range
     * shows its full calendar rather than only the days that sold something.
     *
     * @param  array<string, mixed>  $scope
     * @return array<int, array<string, mixed>>
     */
    private function byDay(array $scope, string $type): array
    {
        $days = [];
        $blank = ['count' => 0, 'total' => 0.0, 'cash' => 0.0, 'expenses' => 0.0, 'cashExpenses' => 0.0, 'cashRemaining' => 0.0, 'net' => 0.0];

        foreach ($this->dayRange->handle($scope) as $day) {
            $days[$day] = ['date' => $day, ...$blank];
        }

        foreach ($this->tablesForType($type) as $table) {
            $rows = $this->events->handle($table, $scope)
                ->groupBy(DB::raw('DATE(events.realized_at)'))
                ->get([
                    DB::raw('DATE(events.realized_at) as day'),
                    DB::raw(self::COUNT_EXPR.' as c'),
                    DB::raw('COALESCE(SUM(events.realized), 0) as total'),
                ]);

            foreach ($rows as $row) {
                $key = (string) $row->day;
                $days[$key] ??= ['date' => $key, ...$blank];
                $days[$key]['count'] += (int) $row->c;
                $days[$key]['total'] += (float) $row->total;
            }
        }

        foreach ($this->cashDaily($scope, $type) as $day => $amount) {
            $days[$day] ??= ['date' => $day, ...$blank];
            $days[$day]['cash'] += $amount;
        }

        // Task 87: a day with an expense and no sales is already in the loop (the range comes from
        // BuildReportDayRange), so it shows with a negative remainder — which is correct.
        foreach ($this->expensesDaily($scope) as $day => $amount) {
            $days[$day] ??= ['date' => $day, ...$blank];
            $days[$day]['expenses'] += $amount['all'];
            $days[$day]['cashExpenses'] += $amount['cash'];
        }

        // Task 97: the remainder is of cash, not of everything collected. Task 110: minus only what
        // was paid from the drawer — the "expenses" column stays the total (the client's words).
        foreach ($days as $day => $row) {
            $days[$day]['cashRemaining'] = round($row['cash'] - $row['cashExpenses'], 2);
            // Task 120: net = total minus all expenses (cash and transfer).
            $days[$day]['net'] = round($row['total'] - $row['expenses'], 2);
        }

        ksort($days);

        return array_values($days);
    }

    /**
     * Expenses of each day in the range — the `expenses` table alone.
     *
     * ⚠️ Deliberately **does not include the value of received stock**. The daily report adds the
     * two under "purchases" (DailyReportController::purchasesDaily), and the client's words here,
     * "the total value of expenses recorded in the system", mean this table alone. Mixing them
     * makes two reports show different figures for the same day under similar names.
     *
     * An expense has no type, so the "products/services" filter does not affect it — the column
     * shows the day's full expenses in all three cases.
     *
     * Task 110: `all` is every expense, and `cash` those paid from the cashier's drawer.
     *
     * @param  array<string, mixed>  $scope
     * @return array<string, array{all: float, cash: float}>
     */
    private function expensesDaily(array $scope): array
    {
        $daily = [];

        $rows = $this->countedExpenses($scope)
            ->groupBy(DB::raw('DATE(date)'))
            ->selectRaw('DATE(date) as day, COALESCE(SUM(total), 0) as amount')
            ->selectRaw('COALESCE(SUM(CASE WHEN paid_from = ? THEN total ELSE 0 END), 0) as cash_amount', [ExpenseSourceEnum::CashDrawer->value])
            ->get();

        foreach ($rows as $row) {
            $daily[(string) $row->day] = ['all' => (float) $row->amount, 'cash' => (float) $row->cash_amount];
        }

        return $daily;
    }

    /**
     * The scope's expenses counted in the report — the single basis for the day column and for
     * distributing transfers over the methods.
     *
     * @param  array<string, mixed>  $scope
     */
    private function countedExpenses(array $scope): Builder
    {
        return DB::table('expenses')
            // DB::table bypasses the soft delete scope, so the condition is explicit — otherwise a
            // deleted expense would count (the same trap this report once fell into).
            ->whereNull('deleted_at')
            // Task 123: approved and unapproved together — "approving an expense does not mean
            // recording it or adding it to the accounts, but fixing it and locking its editing".
            // Reverses Task 113. Task 157: an employee request, however, is not counted before the
            // accountant accepts it.
            ->where(Expense::counted())
            ->when($scope['branchIds'], fn ($q) => $q->whereIn('branch_id', $scope['branchIds']))
            ->when($scope['from'], fn ($q) => $q->where('date', '>=', $scope['from']))
            ->when($scope['to'], fn ($q) => $q->where('date', '<=', $scope['to']));
    }

    /**
     * Task 234 — a transfer expense on its method's row: the expense's bank account is linked to a
     * payment method (`bank_accounts.payment_method_id`), just as a cash expense is subtracted on
     * the cash row. A method with an expense and no collection in the period gets a zero row; and
     * the expense of an unlinked account stays in the total only (the UI points it out).
     *
     * Deliberately outside byPaymentMethod: account reconciliation reads the collection rows alone.
     *
     * @param  array<int, array<string, mixed>>  $methods
     * @param  array<string, mixed>  $scope
     * @return array<int, array<string, mixed>>
     */
    private function withTransferExpenses(array $methods, array $scope): array
    {
        $byAccount = $this->countedExpenses($scope)
            ->where('paid_from', ExpenseSourceEnum::CompanyTransfer->value)
            ->whereNotNull('bank_account_id')
            ->groupBy('bank_account_id')
            ->selectRaw('bank_account_id, COALESCE(SUM(total), 0) as amount')
            ->pluck('amount', 'bank_account_id');

        $byMethod = [];
        foreach (BankAccount::withTrashed()->whereKey($byAccount->keys())->whereNotNull('payment_method_id')->pluck('payment_method_id', 'id') as $accountId => $methodId) {
            $byMethod[$methodId] = ($byMethod[$methodId] ?? 0) + (float) $byAccount[$accountId];
        }

        $rows = collect($methods)->keyBy(fn ($row) => $row['methodId'] ?? 0);

        foreach (PaymentMethod::withTrashed()->findMany(array_diff(array_keys($byMethod), $rows->keys()->all())) as $method) {
            $rows[$method->id] = [
                'methodId' => $method->id,
                'methodName' => $method->name,
                'isCash' => (bool) $method->is_cash,
                'isNetwork' => (bool) $method->is_network,
                'count' => 0,
                'total' => 0.0,
                'refunds' => 0.0,
            ];
        }

        return $rows
            ->map(fn ($row) => [...$row, 'transferExpenses' => round($byMethod[$row['methodId'] ?? 0] ?? 0, 2)])
            ->values()
            ->all();
    }

    /**
     * Task 97 — what was collected through cash methods (`payment_methods.is_cash`) per day.
     *
     * Each collection event's method is its own (a cash deposit is cash even if the rest was
     * settled by network), and a refund is a negative event under its invoice's method — so a cash
     * refund reduces cash.
     *
     * @param  array<string, mixed>  $scope
     * @return array<string, float>
     */
    private function cashDaily(array $scope, string $type): array
    {
        $daily = [];

        foreach ($this->tablesForType($type) as $table) {
            $rows = $this->events->handle($table, $scope)
                ->join('payment_methods', 'payment_methods.id', '=', 'events.payment_method_id')
                ->where('payment_methods.is_cash', true)
                ->groupBy(DB::raw('DATE(events.realized_at)'))
                ->get([
                    DB::raw('DATE(events.realized_at) as day'),
                    DB::raw('COALESCE(SUM(events.realized), 0) as total'),
                ]);

            foreach ($rows as $row) {
                $day = (string) $row->day;
                $daily[$day] = ($daily[$day] ?? 0.0) + (float) $row->total;
            }
        }

        return $daily;
    }

    /**
     * Revenue per employee, merged across both tables — a helper's share moves
     * from the invoice creator to the helper (task 204).
     *
     * @param  array<string, mixed>  $scope
     * @return array<int, array<string, mixed>>
     */
    private function byEmployee(array $scope, string $type): array
    {
        $employees = [];

        foreach ($this->tablesForType($type) as $table) {
            $rows = $this->events->perEmployee($table, $scope)
                ->join('users', 'users.id', '=', 'events.user_id')
                ->groupBy('events.user_id', 'users.name')
                ->get([
                    DB::raw('events.user_id as user_id'),
                    'users.name as user_name',
                    DB::raw(self::COUNT_EXPR.' as c'),
                    DB::raw('COALESCE(SUM(events.realized), 0) as total'),
                ]);

            foreach ($rows as $row) {
                $key = (int) $row->user_id;
                $employees[$key] ??= ['userId' => $key, 'userName' => $row->user_name, 'count' => 0, 'total' => 0.0];
                $employees[$key]['count'] += (int) $row->c;
                $employees[$key]['total'] += (float) $row->total;
            }
        }

        return $this->sortedByTotal($employees);
    }

    /**
     * Revenue per payment method. Invoices without one are grouped as "unspecified".
     *
     * @param  array<string, mixed>  $scope
     * @return array<int, array<string, mixed>>
     */
    private function byPaymentMethod(array $scope, string $type): array
    {
        $methods = [];

        foreach ($this->tablesForType($type) as $table) {
            $rows = $this->events->handle($table, $scope)
                ->leftJoin('payment_methods', 'payment_methods.id', '=', 'events.payment_method_id')
                ->groupBy('events.payment_method_id', 'payment_methods.name', 'payment_methods.is_cash', 'payment_methods.is_network')
                ->get([
                    DB::raw('events.payment_method_id as method_id'),
                    'payment_methods.name as method_name',
                    'payment_methods.is_cash as is_cash',
                    'payment_methods.is_network as is_network',
                    DB::raw(self::COUNT_EXPR.' as c'),
                    DB::raw('COALESCE(SUM(events.realized), 0) as total'),
                    // Task 131: refunds shown (positive), while `total` stays net of them.
                    DB::raw(self::REFUNDS_EXPR.' as refunds'),
                ]);

            foreach ($rows as $row) {
                $key = $row->method_id !== null ? (int) $row->method_id : 0;
                $methods[$key] ??= [
                    'methodId' => $row->method_id !== null ? (int) $row->method_id : null,
                    'methodName' => $row->method_name ?? 'غير محدد',
                    'isCash' => (bool) $row->is_cash,
                    'isNetwork' => (bool) $row->is_network,
                    'count' => 0,
                    'total' => 0.0,
                    'refunds' => 0.0,
                ];
                $methods[$key]['count'] += (int) $row->c;
                $methods[$key]['total'] += (float) $row->total;
                $methods[$key]['refunds'] += (float) $row->refunds;
            }
        }

        return $this->sortedByTotal($methods);
    }

    /**
     * Revenue per branch (super-admin only), merged across both tables.
     *
     * @param  array<string, mixed>  $scope
     * @return array<int, array<string, mixed>>
     */
    private function byBranch(array $scope, string $type): array
    {
        $branches = [];

        foreach ($this->tablesForType($type) as $table) {
            $rows = $this->events->handle($table, $scope)
                ->join('branches', 'branches.id', '=', 'events.branch_id')
                ->groupBy('events.branch_id', 'branches.name')
                ->get([
                    DB::raw('events.branch_id as branch_id'),
                    'branches.name as branch_name',
                    DB::raw(self::COUNT_EXPR.' as c'),
                    DB::raw('COALESCE(SUM(events.realized), 0) as total'),
                ]);

            foreach ($rows as $row) {
                $key = (int) $row->branch_id;
                $branches[$key] ??= ['branchId' => $key, 'branchName' => $row->branch_name, 'count' => 0, 'total' => 0.0];
                $branches[$key]['count'] += (int) $row->c;
                $branches[$key]['total'] += (float) $row->total;
            }
        }

        return $this->sortedByTotal($branches);
    }

    /**
     * Detail rows for the Excel export, merged and sorted by date — one row per collection event,
     * so an invoice paid off in instalments lists each of them under the same invoice number, and a
     * refund lists as a negative row of its own under the movement column.
     *
     * Task 178: and the same rows under each payment method on the page — so their sum matches the
     * method's figure.
     *
     * @param  array<string, mixed>  $scope
     * @return Collection<int, array<string, mixed>>
     */
    private function detailInvoices(array $scope, string $type): Collection
    {
        $rows = collect();

        foreach ($this->tablesForType($type) as $table) {
            $typeLabel = $table === 'product_invoices' ? 'منتجات' : 'خدمات';

            $records = $this->events->handle($table, $scope)
                ->join('users', 'users.id', '=', 'events.user_id')
                ->leftJoin('branches', 'branches.id', '=', 'events.branch_id')
                ->leftJoin('payment_methods', 'payment_methods.id', '=', 'events.payment_method_id')
                ->get([
                    DB::raw('events.invoice_id as invoice_id'),
                    DB::raw('events.invoice_number as invoice_number'),
                    DB::raw('events.invoice_created_at as invoice_created_at'),
                    DB::raw('events.payment_method_id as method_id'),
                    DB::raw('events.realized_at as paid_at'),
                    'branches.name as branch_name',
                    'users.name as user_name',
                    'payment_methods.name as method_name',
                    DB::raw('events.subtotal_share as subtotal'),
                    DB::raw('events.discounts_share as discounts'),
                    DB::raw('events.vat_share as vat'),
                    DB::raw('events.shipping_share as shipping'),
                    DB::raw('events.realized as total'),
                    DB::raw('events.refunded as refunded'),
                ]);

            foreach ($records as $r) {
                $rows->push([
                    'invoiceId' => (int) $r->invoice_id,
                    'invoiceType' => $table === 'product_invoices' ? 'product' : 'service',
                    'invoiceNumber' => $r->invoice_number,
                    'invoiceCreatedAt' => Carbon::parse($r->invoice_created_at)->toIso8601String(),
                    // The same key as byPaymentMethod: "unspecified" = 0.
                    'methodId' => (int) $r->method_id,
                    'type' => $typeLabel,
                    // A negative event is a refund and anything else a collection — so no reader
                    // meets an unexplained negative number in the sheet.
                    'kind' => (float) $r->refunded > 0 ? 'مرتجع' : 'تحصيل',
                    'branchName' => $r->branch_name,
                    'userName' => $r->user_name,
                    'methodName' => $r->method_name ?? 'غير محدد',
                    'subtotal' => (float) $r->subtotal,
                    'discounts' => (float) $r->discounts,
                    'vat' => (float) $r->vat,
                    'shipping' => (float) $r->shipping,
                    'total' => (float) $r->total,
                    'paidAt' => $r->paid_at ? Carbon::parse($r->paid_at)->toIso8601String() : null,
                ]);
            }
        }

        return $rows->sortBy('paidAt')->values();
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function sortedByTotal(array $rows): array
    {
        usort($rows, fn ($a, $b) => $b['total'] <=> $a['total']);

        return array_values($rows);
    }
}
