<?php

namespace App\Http\Controllers;

use App\Actions\Report\ResolveReportScope;
use App\Http\Controllers\Concerns\BuildsPagedProps;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\DeliveryProvider;
use App\Models\ExpenseCategory;
use App\Models\ServiceInvoiceShipment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Task 93 — "today's delivery log": operational follow-up, not a settlement of dues.
 *
 * The client asked for it to know every morning what each driver has: how many deliveries, where
 * to, and for how much.
 *
 * Task 111: the driver's wage is settled **per delivery** (DeliverySettlementController) — an
 * expense linked to the delivery, not a driver balance. Still outside the log: driver balances and
 * bulk payments, either of which would open the door to a second agent system (M26).
 *
 * One query on `service_invoice_shipments` with its invoice — delivery is for services only, so no
 * union with the products table. Task 170: a row is a delivery, not an invoice, so an invoice with
 * two drivers is two rows.
 */
class DeliveryLogController extends Controller
{
    use BuildsPagedProps;

    private const PER_PAGE = 25;

    public function index(Request $request, ResolveReportScope $resolveScope): Response
    {
        // Task 127: reading the log — the accountant included, unlike managing drivers.
        Gate::authorize('viewDeliveries', DeliveryProvider::class);

        $scope = $resolveScope->handle($request);

        $providerId = $request->filled('provider') ? (int) $request->input('provider') : null;

        // ⚠️ Every column is qualified with its table name: `byProvider()` joins
        // `delivery_providers`, which also has a `branch_id`, so a bare column makes the query
        // ambiguous and it fails.
        $base = ServiceInvoiceShipment::query()
            ->approved()
            ->join('service_invoices', 'service_invoices.id', '=', 'service_invoice_shipments.service_invoice_id')
            ->whereNull('service_invoices.deleted_at')
            // A delivery without a provider was never shipped, so it has no place in the drivers'
            // log.
            ->whereNotNull('service_invoice_shipments.provider_id')
            // Cancelled and returned ones have no trip to follow.
            ->whereNotIn('service_invoices.status', ['cancelled', 'returned'])
            ->when($scope['branchId'], fn ($q, $branchId) => $q->where('service_invoices.branch_id', $branchId))
            ->when($providerId, fn ($q, $id) => $q->where('service_invoice_shipments.provider_id', $id))
            // Dated by the day the order was created: the trip follows the order, not its
            // collection.
            ->whereBetween('service_invoices.created_at', [$scope['from'], $scope['to']]);

        $rows = (clone $base)
            ->select('service_invoice_shipments.*')
            ->with([
                // Task 193: invoicePaid reads the loaded payments — no N+1.
                'invoice.payments:id,invoice_id,invoice_type,amount',
                'invoice.customer:id,full_name,phone',
                'invoice.branch:id,name',
                'invoice.user:id,name',
                'provider:id,name,phone',
                'zone:id,name',
                'settlement.user:id,name',
            ])
            ->orderByDesc('service_invoices.created_at')
            ->orderBy('service_invoice_shipments.id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        // Grouped by driver over the whole range rather than the displayed page: a log that says
        // "three trips for Abu Mohammed" then shows two on the first page is lying.
        $byProvider = $this->byProvider(clone $base);

        return Inertia::render('shipping/deliveries', [
            'deliveries' => $this->pagedProp($rows, fn (ServiceInvoiceShipment $shipment) => [
                'id' => $shipment->id,
                'invoiceId' => $shipment->service_invoice_id,
                'invoiceNumber' => $shipment->invoice->invoice_number,
                'createdAt' => $shipment->invoice->created_at?->toIso8601String(),
                // The employee who issued the invoice.
                'employeeName' => $shipment->invoice->user?->name,
                'customerName' => $shipment->invoice->customer?->full_name,
                'customerPhone' => $shipment->invoice->customer?->phone,
                'address' => $shipment->address,
                'zoneName' => $shipment->zone?->name,
                'providerId' => $shipment->provider_id,
                'providerName' => $shipment->provider?->name,
                'providerPhone' => $shipment->provider?->phone,
                'shippingFee' => (float) $shipment->fee,
                'branchName' => $shipment->invoice->branch?->name,
                'statusLabel' => $shipment->invoice->status->label(),
                'branchId' => $shipment->invoice->branch_id,
                // Task 111 — settling the driver's wage, independent of the customer payment status
                // above.
                'settlement' => $shipment->settlementSummary(),
                'invoicePaid' => $shipment->invoice->remainingAmount() == 0,
            ]),
            'byProvider' => $byProvider,
            // The totals are read from the driver rows themselves — a third query would add up what
            // was just added up.
            'totals' => [
                'deliveries' => array_sum(array_column($byProvider, 'deliveries')),
                'fees' => round(array_sum(array_column($byProvider, 'fees')), 2),
                'providers' => count($byProvider),
            ],
            'providers' => $this->providerOptions($scope['branchId']),
            'branches' => $scope['isSuper']
                ? Branch::query()->orderBy('name')->get(['id', 'name'])
                : [],
            'isSuperAdmin' => $scope['isSuper'],
            // The button follows the policy (the two managers and the accountant, Task 152), which
            // is rechecked in DeliverySettlementController. An empty branch only happens for the
            // super admin, who passes `isSuperAdmin` first.
            'canSettle' => Gate::allows('settle', [DeliveryProvider::class, (int) $scope['branchId']]),
            'expenseCategories' => ExpenseCategory::activeOptionsFor($scope['branchId']),
            'bankAccounts' => BankAccount::optionsFor($scope['branchId']),
            'defaultDate' => now()->toDateString(),
            'filters' => [
                'from' => $scope['from']->toDateString(),
                'to' => $scope['to']->toDateString(),
                'branch' => $scope['isSuper'] && $scope['branchId'] ? (string) $scope['branchId'] : null,
                'provider' => $providerId ? (string) $providerId : null,
            ],
        ]);
    }

    /**
     * One row per driver: their number of trips and the total the customer was charged for them.
     *
     * @param  Builder<ServiceInvoiceShipment>  $base
     * @return array<int, array<string, mixed>>
     */
    private function byProvider($base): array
    {
        return $base
            ->join('delivery_providers', 'delivery_providers.id', '=', 'service_invoice_shipments.provider_id')
            ->groupBy('delivery_providers.id', 'delivery_providers.name', 'delivery_providers.phone')
            ->orderByDesc('deliveries')
            ->get([
                'delivery_providers.id as provider_id',
                'delivery_providers.name as provider_name',
                'delivery_providers.phone as provider_phone',
                DB::raw('COUNT(*) as deliveries'),
                DB::raw('COALESCE(SUM(service_invoice_shipments.fee), 0) as fees'),
            ])
            ->map(fn ($row) => [
                'providerId' => (int) $row->provider_id,
                'providerName' => $row->provider_name,
                'providerPhone' => $row->provider_phone,
                'deliveries' => (int) $row->deliveries,
                'fees' => round((float) $row->fees, 2),
            ])
            ->all();
    }

    /**
     * The branch's providers for the filter — active or not, so yesterday's log stays readable
     * after a driver is disabled today.
     *
     * @return Collection<int, DeliveryProvider>
     */
    private function providerOptions(?int $branchId): Collection
    {
        return DeliveryProvider::query()
            ->when($branchId, fn ($q, $id) => $q->where('branch_id', $id))
            ->orderBy('name')
            ->get(['id', 'name']);
    }
}
