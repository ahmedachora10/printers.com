<?php

namespace App\Http\Controllers;

use App\Actions\Report\BuildReportDayRange;
use App\Actions\Report\ResolveReportScope;
use App\Enums\InvoiceStatusEnum;
use App\Enums\StockMovementTypeEnum;
use App\Exports\MaterialsReportExport;
use App\Http\Requests\Report\MaterialsReportFilterRequest;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\Product;
use App\Models\ProductInvoice;
use App\Models\Refund;
use App\Models\ServiceInvoice;
use App\Support\IdList;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Materials consumption report: what actually left stock, what refunds returned to it, and for how
 * much.
 *
 * It has two sources, because a material leaves the shelf in two ways:
 *   1. **a service consumed it** — the service recipe is deducted when its invoice is approved.
 *   2. **a direct sale** — a product invoice in which the center sells the material itself to the
 *      customer.
 * Everything in stock is a material, so both sources read the same thing: a quantity that left the
 * shelf. The report has nothing to do with sales profit — it is a consumption report, not a
 * cost-of-goods-sold report.
 *
 * The source is the stock ledger itself, not the service recipes: a written movement is what
 * actually happened, so a recipe edited after the sale does not rewrite consumption history. Hence
 * **the net is the sum of the signed `qty` with its sign inverted** — issues are negative in the
 * ledger and returns positive, so refunds subtract themselves without a parallel computation. The
 * cost comes from the `unit_cost` stored at the moment of the movement, not from the product's cost
 * today.
 *
 * Its audience and branch limits are those of the expenses report, through ResolveReportScope.
 */
class MaterialsReportController extends Controller
{
    public function __construct(private readonly BuildReportDayRange $dayRange) {}

    public function index(MaterialsReportFilterRequest $request, ResolveReportScope $resolveScope): Response
    {
        $scope = $this->scope($request, $resolveScope);

        return Inertia::render('reports/materials/index', [
            'totals' => $this->totals($scope),
            'byProduct' => $this->byProduct($scope),
            'byService' => $this->byService($scope),
            'byDay' => $this->byDay($scope),
            'movements' => $this->detailRows($scope),
            'filters' => [
                'from' => $scope['from']?->toDateString(),
                'to' => $scope['to']?->toDateString(),
                'branch' => $scope['isSuper'] && $scope['branchIds'] ? implode(',', $scope['branchIds']) : null,
                'product' => implode(',', $scope['productIds']) ?: null,
                'service' => implode(',', $scope['serviceIds']) ?: null,
            ],
            'defaultDate' => Carbon::today()->toDateString(),
            'branches' => $scope['isSuper']
                ? Branch::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                : [],
            'products' => $this->productOptions($scope),
            'services' => $this->serviceOptions($scope),
            'isSuperAdmin' => $scope['isSuper'],
        ]);
    }

    public function export(MaterialsReportFilterRequest $request, ResolveReportScope $resolveScope): BinaryFileResponse|HttpResponse
    {
        $scope = $this->scope($request, $resolveScope);

        return Excel::download(
            new MaterialsReportExport($this->detailRows($scope)),
            'materials-report-'.now()->format('Y-m-d').'.xlsx',
        );
    }

    /**
     * The shared scope plus this report's two filters: a specific material or a specific service.
     *
     * Task 246: branch, material and service are lists ("3,7"), empty = all.
     *
     * @return array{isSuper: bool, branchId: ?int, branchIds: list<int>, productIds: list<int>, serviceIds: list<int>, from: Carbon, to: Carbon}
     */
    private function scope(MaterialsReportFilterRequest $request, ResolveReportScope $resolveScope): array
    {
        return [
            ...$resolveScope->handle($request),
            'productIds' => IdList::parse($request->input('product')),
            'serviceIds' => IdList::parse($request->input('service')),
        ];
    }

    /**
     * Consumption movements within the scope — issues and returns, from both sources.
     *
     * The join to the service line is a LEFT join: movements from before the column was added have
     * no line, and direct sale movements never have a service line, so dropping either would
     * silently understate the report.
     *
     * @param  array<string, mixed>  $scope
     */
    private function baseQuery(array $scope): Builder
    {
        return DB::table('stock_movements')
            ->leftJoin('service_invoice_lines', 'service_invoice_lines.id', '=', 'stock_movements.service_invoice_line_id')
            ->where(fn (Builder $q) => $q
                // Service materials: no status condition on them, since the movement itself is only
                // written at approval, and a return writes an opposite movement under the same
                // invoice.
                ->where(fn (Builder $s) => $s
                    ->where('stock_movements.reference_type', ServiceInvoice::class)
                    ->whereIn('stock_movements.type', [
                        StockMovementTypeEnum::SALE_OUT->value,
                        StockMovementTypeEnum::RETURN_IN->value,
                    ]))
                // Direct sale: a product invoice deducts stock as soon as it is created even if
                // due, so the report is limited here to paid ones, to read what services read —
                // consumption only counts after the invoice is approved.
                ->orWhere(fn (Builder $p) => $p
                    ->where('stock_movements.reference_type', ProductInvoice::class)
                    // And returns under the same invoice: an edit that reduced its quantity.
                    ->whereIn('stock_movements.type', [
                        StockMovementTypeEnum::SALE_OUT->value,
                        StockMovementTypeEnum::RETURN_IN->value,
                    ])
                    ->whereIn('stock_movements.reference_id', $this->settledProductInvoices()))
                // And their refunds — written under Refund rather than the invoice — limited to the
                // same set of invoices: otherwise an orphan return with no matching issue would
                // appear and be subtracted twice, the very mistake the daily report once made.
                ->orWhere(fn (Builder $r) => $r
                    ->where('stock_movements.reference_type', Refund::class)
                    ->where('stock_movements.type', StockMovementTypeEnum::RETURN_IN->value)
                    ->whereIn('stock_movements.reference_id', $this->settledProductRefunds()))
            )
            ->when($scope['branchIds'], fn ($q) => $q->whereIn('stock_movements.branch_id', $scope['branchIds']))
            ->when($scope['productIds'], fn ($q) => $q->whereIn('stock_movements.product_id', $scope['productIds']))
            // The service filter limits the report to service consumption — and a direct sale has
            // no service, so it drops out by itself.
            ->when($scope['serviceIds'], fn ($q) => $q->whereIn('service_invoice_lines.branch_service_id', $scope['serviceIds']))
            ->when($scope['from'], fn ($q) => $q->where('stock_movements.created_at', '>=', $scope['from']))
            ->when($scope['to'], fn ($q) => $q->where('stock_movements.created_at', '<=', $scope['to']));
    }

    /**
     * Fully paid product invoices — the counterpart of an "approved invoice" for services: there
     * materials are consumed the moment the status becomes PAID, and a partially paid one consumes
     * nothing.
     */
    private function settledProductInvoices(): Closure
    {
        return fn (Builder $q) => $q
            ->select('id')
            ->from('product_invoices')
            ->where('status', InvoiceStatusEnum::PAID->value)
            ->whereNull('deleted_at');
    }

    /** The refunds of those invoices only, so every return faces its issue. */
    private function settledProductRefunds(): Closure
    {
        return fn (Builder $q) => $q
            ->select('id')
            ->from('refunds')
            ->where('invoice_type', ProductInvoice::class)
            ->whereNull('deleted_at')
            ->whereIn('invoice_id', $this->settledProductInvoices());
    }

    /**
     * The cards: net quantity consumed, its cost, and how many materials and invoices are behind
     * it.
     *
     * @param  array<string, mixed>  $scope
     * @return array<string, float|int>
     */
    private function totals(array $scope): array
    {
        // Counting invoices separates the two types: `reference_id` identifies within its table,
        // not across, so service invoice 7 is not product invoice 7, and putting both in one COUNT
        // DISTINCT would count them as a single invoice. Refund rows do not count as a third
        // invoice — theirs is already counted in its issue.
        $row = $this->baseQuery($scope)
            ->selectRaw('COALESCE(SUM(-stock_movements.qty), 0) as net_qty')
            ->selectRaw('COALESCE(SUM(-stock_movements.qty * COALESCE(stock_movements.unit_cost, 0)), 0) as net_cost')
            ->selectRaw('COUNT(DISTINCT stock_movements.product_id) as products')
            ->selectRaw(
                'COUNT(DISTINCT CASE WHEN stock_movements.reference_type = ? THEN stock_movements.reference_id END)'
                .' + COUNT(DISTINCT CASE WHEN stock_movements.reference_type = ? THEN stock_movements.reference_id END) as invoices',
                [ServiceInvoice::class, ProductInvoice::class],
            )
            ->first();

        return [
            'netQty' => round((float) $row->net_qty, 2),
            'netCost' => round((float) $row->net_cost, 2),
            'productCount' => (int) $row->products,
            'invoiceCount' => (int) $row->invoices,
        ];
    }

    /**
     * Consumption per material, most expensive first.
     *
     * @param  array<string, mixed>  $scope
     * @return array<int, array<string, mixed>>
     */
    private function byProduct(array $scope): array
    {
        return $this->baseQuery($scope)
            ->leftJoin('products', 'products.id', '=', 'stock_movements.product_id')
            ->leftJoin('product_units', 'product_units.id', '=', 'products.unit_id')
            ->groupBy('stock_movements.product_id', 'products.name', 'products.pricing_type', 'product_units.name')
            ->orderByDesc(DB::raw('SUM(-stock_movements.qty * COALESCE(stock_movements.unit_cost, 0))'))
            ->get([
                'stock_movements.product_id as product_id',
                'products.name as product_name',
                'products.pricing_type as pricing_type',
                'product_units.name as unit_name',
                DB::raw('COALESCE(SUM(-stock_movements.qty), 0) as net_qty'),
                DB::raw('COALESCE(SUM(-stock_movements.qty * COALESCE(stock_movements.unit_cost, 0)), 0) as net_cost'),
            ])
            ->map(fn ($row) => [
                'productId' => (int) $row->product_id,
                'name' => $row->product_name ?? 'خامة محذوفة',
                'unitName' => $row->pricing_type === 'sqm' ? 'متر مربع' : $row->unit_name,
                'netQty' => round((float) $row->net_qty, 2),
                'netCost' => round((float) $row->net_cost, 2),
            ])
            ->values()
            ->all();
    }

    /**
     * Consumption per source: a row for each service, and a single row for all direct sales.
     *
     * Direct sales are deliberately not broken down here by product name — the "by material" table
     * above says it all, so repeating it here is noise rather than information. This table answers
     * another question: where the material went, not which material went.
     *
     * Movements from before the service line column was added have no service, so they stay in
     * their own explicit row instead of disappearing from the report or mixing with direct sales.
     *
     * @param  array<string, mixed>  $scope
     * @return array<int, array<string, mixed>>
     */
    private function byService(array $scope): array
    {
        $rows = $this->baseQuery($scope)
            ->groupBy(
                'stock_movements.reference_type',
                'service_invoice_lines.branch_service_id',
                'service_invoice_lines.service_name',
            )
            ->get([
                'stock_movements.reference_type as reference_type',
                'service_invoice_lines.branch_service_id as branch_service_id',
                'service_invoice_lines.service_name as service_name',
                DB::raw('COALESCE(SUM(-stock_movements.qty), 0) as net_qty'),
                DB::raw('COALESCE(SUM(-stock_movements.qty * COALESCE(stock_movements.unit_cost, 0)), 0) as net_cost'),
                DB::raw('COUNT(DISTINCT stock_movements.reference_id) as invoices'),
            ]);

        $services = [];
        $direct = ['netQty' => 0.0, 'netCost' => 0.0, 'invoiceCount' => 0, 'seen' => false];

        foreach ($rows as $row) {
            if ($row->reference_type === ServiceInvoice::class) {
                $services[] = [
                    'sourceKey' => 'service-'.($row->branch_service_id ?? 'none'),
                    'branchServiceId' => $row->branch_service_id !== null ? (int) $row->branch_service_id : null,
                    'name' => $row->service_name ?? 'غير منسوبة لخدمة',
                    'netQty' => round((float) $row->net_qty, 2),
                    'netCost' => round((float) $row->net_cost, 2),
                    'invoiceCount' => (int) $row->invoices,
                ];

                continue;
            }

            $direct['seen'] = true;
            $direct['netQty'] += (float) $row->net_qty;
            $direct['netCost'] += (float) $row->net_cost;

            // The invoice count comes from the issue row alone: a refund row's ids are refund ids,
            // not invoice ids, so adding the two counts would double a refunded invoice.
            if ($row->reference_type === ProductInvoice::class) {
                $direct['invoiceCount'] += (int) $row->invoices;
            }
        }

        if ($direct['seen']) {
            $services[] = [
                'sourceKey' => 'direct',
                'branchServiceId' => null,
                'name' => 'بيع مباشر',
                'netQty' => round($direct['netQty'], 2),
                'netCost' => round($direct['netCost'], 2),
                'invoiceCount' => $direct['invoiceCount'],
            ];
        }

        usort($services, fn (array $a, array $b) => $b['netCost'] <=> $a['netCost']);

        return $services;
    }

    /**
     * Consumption per day, silent days included, so the table reads as a full calendar.
     *
     * @param  array<string, mixed>  $scope
     * @return array<int, array<string, mixed>>
     */
    private function byDay(array $scope): array
    {
        $days = [];

        foreach ($this->dayRange->handle($scope) as $day) {
            $days[$day] = ['date' => $day, 'netQty' => 0.0, 'netCost' => 0.0];
        }

        $rows = $this->baseQuery($scope)
            ->groupBy(DB::raw('DATE(stock_movements.created_at)'))
            ->get([
                DB::raw('DATE(stock_movements.created_at) as day'),
                DB::raw('COALESCE(SUM(-stock_movements.qty), 0) as net_qty'),
                DB::raw('COALESCE(SUM(-stock_movements.qty * COALESCE(stock_movements.unit_cost, 0)), 0) as net_cost'),
            ]);

        foreach ($rows as $row) {
            $day = (string) $row->day;
            $days[$day] = [
                'date' => $day,
                'netQty' => round((float) $row->net_qty, 2),
                'netCost' => round((float) $row->net_cost, 2),
            ];
        }

        ksort($days);

        return array_values($days);
    }

    /**
     * The detail: one movement per row, newest first. Feeds both the table and the export, so the
     * sheet never differs from the screen.
     *
     * @param  array<string, mixed>  $scope
     * @return Collection<int, array<string, mixed>>
     */
    private function detailRows(array $scope): Collection
    {
        return $this->baseQuery($scope)
            ->leftJoin('products', 'products.id', '=', 'stock_movements.product_id')
            ->leftJoin('product_units', 'product_units.id', '=', 'products.unit_id')
            // Every join is conditioned on the reference type: `reference_id` identifies within its
            // table, not across, so an unconditional join would attribute the movement of product
            // invoice 7 to service invoice 7 and print the wrong number.
            ->leftJoin('service_invoices', fn ($join) => $join
                ->on('service_invoices.id', '=', 'stock_movements.reference_id')
                ->where('stock_movements.reference_type', '=', ServiceInvoice::class))
            ->leftJoin('product_invoices', fn ($join) => $join
                ->on('product_invoices.id', '=', 'stock_movements.reference_id')
                ->where('stock_movements.reference_type', '=', ProductInvoice::class))
            // A refund movement references the refund itself, with its invoice behind it through a
            // second join.
            ->leftJoin('refunds', fn ($join) => $join
                ->on('refunds.id', '=', 'stock_movements.reference_id')
                ->where('stock_movements.reference_type', '=', Refund::class))
            ->leftJoin('product_invoices as refunded_invoices', 'refunded_invoices.id', '=', 'refunds.invoice_id')
            ->leftJoin('branches', 'branches.id', '=', 'stock_movements.branch_id')
            ->leftJoin('users', 'users.id', '=', 'stock_movements.created_by')
            ->orderByDesc('stock_movements.created_at')
            ->orderByDesc('stock_movements.id')
            ->get([
                'stock_movements.id as id',
                'stock_movements.created_at as created_at',
                'stock_movements.type as type',
                'stock_movements.qty as qty',
                'stock_movements.unit_cost as unit_cost',
                'stock_movements.reference_type as reference_type',
                'products.name as product_name',
                'products.pricing_type as pricing_type',
                'product_units.name as unit_name',
                'service_invoice_lines.service_name as service_name',
                DB::raw('COALESCE(service_invoices.invoice_number, product_invoices.invoice_number, refunded_invoices.invoice_number) as invoice_number'),
                DB::raw('COALESCE(service_invoices.id, product_invoices.id, refunded_invoices.id) as invoice_id'),
                'branches.name as branch_name',
                'users.name as user_name',
            ])
            ->map(function ($row) {
                $type = StockMovementTypeEnum::from((string) $row->type);
                $qty = (float) $row->qty;
                $unitCost = (float) $row->unit_cost;

                return [
                    'id' => (int) $row->id,
                    'date' => Carbon::parse($row->created_at)->toDateString(),
                    'direction' => $type->value,
                    'directionLabel' => $type === StockMovementTypeEnum::RETURN_IN ? 'إرجاع' : 'صرف',
                    'productName' => $row->product_name ?? 'خامة محذوفة',
                    'unitName' => $row->pricing_type === 'sqm' ? 'متر مربع' : $row->unit_name,
                    // The quantity is shown positive with its direction in the adjacent column —
                    // the cost, however, is signed, so the column's sum reads as the net directly.
                    'qty' => round(abs($qty), 2),
                    'unitCost' => round($unitCost, 2),
                    'cost' => round(-$qty * $unitCost, 2),
                    // The row's source: the name of the service that drew it, or "direct sale" for
                    // what left through a product invoice — the product name is in the adjacent
                    // column, so it is not repeated.
                    'serviceName' => $row->reference_type === ServiceInvoice::class
                        ? $row->service_name
                        : 'بيع مباشر',
                    'invoiceId' => $row->invoice_id !== null ? (int) $row->invoice_id : null,
                    'invoiceNumber' => $row->invoice_number,
                    'branchName' => $row->branch_name,
                    'userName' => $row->user_name,
                ];
            })
            ->values();
    }

    /**
     * Materials that have consumption to filter by: those defined on a service or sold directly on
     * a paid invoice — not every stock product, since one that never moved is an empty row.
     *
     * @param  array<string, mixed>  $scope
     * @return array<int, array<string, mixed>>
     */
    private function productOptions(array $scope): array
    {
        return Product::query()
            ->where(fn ($q) => $q
                ->whereIn('id', DB::table('branch_service_materials')->select('product_id'))
                ->orWhereIn('id', DB::table('product_invoice_lines')
                    ->select('product_id')
                    ->whereNotNull('product_id')
                    ->whereIn('invoice_id', $this->settledProductInvoices())))
            ->when($scope['branchIds'], fn ($q) => $q->whereIn('branch_id', $scope['branchIds']))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Product $p) => ['id' => $p->id, 'name' => $p->name])
            ->all();
    }

    /**
     * Services that have materials defined.
     *
     * @param  array<string, mixed>  $scope
     * @return array<int, array<string, mixed>>
     */
    private function serviceOptions(array $scope): array
    {
        return BranchService::query()
            ->whereIn('id', DB::table('branch_service_materials')->select('branch_service_id'))
            ->when($scope['branchIds'], fn ($q) => $q->whereIn('branch_id', $scope['branchIds']))
            ->with('serviceTemplate:id,name')
            ->get()
            ->map(fn (BranchService $s) => ['id' => $s->id, 'name' => $s->serviceTemplate?->name])
            ->filter(fn (array $s) => $s['name'] !== null)
            ->sortBy('name')
            ->values()
            ->all();
    }
}
