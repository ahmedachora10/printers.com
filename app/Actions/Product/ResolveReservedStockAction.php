<?php

namespace App\Actions\Product;

use App\Enums\InvoiceStatusEnum;
use App\Enums\StockMovementTypeEnum;
use App\Models\BranchServiceMaterial;
use App\Models\ServiceInvoice;
use App\Models\ServiceInvoiceLine;
use App\Models\StockMovement;
use Illuminate\Support\Collection;

/**
 * Task 276: "reserved" — what unpaid service invoices (due or partially paid) will draw from stock
 * but have not yet: their services' materials, and the product sold as a service (drawn at the
 * first payment). The quantity uses the same issue formula (`billableQty` × `consumptionFor`), and
 * a drawn line is recognised by its net movements as in
 * ConsumeServiceMaterialsAction::pendingLines. A product invoice draws at the sale, so it reserves
 * nothing.
 *
 * For display and alerts only — it does not block a sale (client answers 17/12).
 */
class ResolveReservedStockAction
{
    /**
     * @param  iterable<int>  $productIds  Branch rows
     * @return Collection<int, float> productId ⇒ reserved quantity
     */
    public function handle(iterable $productIds): Collection
    {
        $ids = collect($productIds);
        $ofProducts = fn ($q) => $q->whereIn('product_id', $ids);

        $lines = ServiceInvoiceLine::query()
            ->whereHas('invoice', fn ($q) => $q->whereIn('status', [InvoiceStatusEnum::DUE, InvoiceStatusEnum::PARTIALLY_PAID]))
            ->whereHas('branchService.materials', $ofProducts)
            ->with(['branchService.materials' => $ofProducts])
            ->get();

        $drawn = StockMovement::query()
            ->where('reference_type', ServiceInvoice::class)
            ->whereIn('service_invoice_line_id', $lines->modelKeys())
            ->whereIn('type', [StockMovementTypeEnum::SALE_OUT, StockMovementTypeEnum::RETURN_IN])
            ->groupBy('service_invoice_line_id', 'product_id')
            ->havingRaw('ROUND(SUM(qty), 2) < 0')
            ->pluck('service_invoice_line_id')
            ->flip();

        return $lines
            ->reject(fn (ServiceInvoiceLine $line) => $drawn->has($line->id))
            ->flatMap(fn (ServiceInvoiceLine $line) => $line->branchService->materials->map(fn (BranchServiceMaterial $m) => [
                'product' => $m->product_id,
                'qty' => $m->consumptionFor($line->billableQty()),
            ]))
            ->groupBy('product')
            ->map(fn (Collection $rows) => round($rows->sum('qty'), 2));
    }
}
