<?php

namespace App\Actions\ServiceInvoice;

use App\Actions\StockMovement\RecordStockMovementAction;
use App\Enums\StockMovementTypeEnum;
use App\Models\BranchServiceMaterial;
use App\Models\ServiceInvoice;
use App\Models\ServiceInvoiceLine;
use App\Models\StockMovement;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;

/**
 * Task 50 (and the stock half of Task 54): deducts a service's materials from stock and returns
 * them.
 *
 * The deduction happens when the invoice is **approved**, not when it is created as due — the same
 * moment as commission and loyalty points, since an invoice not approved yet was not carried out
 * and consumed no materials. Except for the line of a product sold as a service
 * (`branch_services.product_id`): it leaves with the first payment, since the customer took the
 * product (MarkServiceInvoicePaidAction::drawProductLines). A return writes a `return_in` movement
 * opposite every issue — without deleting any movement, since the stock ledger is insert-only.
 *
 * The consumption unit is **the line's billed quantity**: pieces for a per-piece service, and the
 * line's area in square meters for a per-meter one — a meter of vinyl per meter of banner sold. It
 * is read from the line's own snapshot (whether it has dimensions), not from today's service
 * definition, so a later pricing change does not rewrite what was sold.
 *
 * The accounting materials cost (`materials_cost`, Task 7) stays as is and is not doubled: these
 * are stock movements, not financial entries, and the two are independent — either may be defined
 * without the other on the same service.
 */
class ConsumeServiceMaterialsAction
{
    public function __construct(
        private readonly RecordStockMovementAction $recordStockMovement,
    ) {}

    /**
     * Draw each line's materials out of stock. Call inside the approval's
     * transaction; a no-op for an invoice whose services define no materials.
     *
     * Stock is allowed to go negative here — refusing to approve an invoice for
     * work already delivered would strand it in the review queue, and a negative
     * balance is exactly the signal that the register needs a count.
     */
    public function consume(ServiceInvoice $invoice, int $actorId, bool $productLinesOnly = false): void
    {
        foreach ($this->pendingLines($invoice, $productLinesOnly) as $line) {
            /** @var ServiceInvoiceLine $line */
            $materials = $line->branchService?->materials ?? collect();
            $billableQty = $line->billableQty();

            foreach ($materials as $material) {
                /** @var BranchServiceMaterial $material */
                $qty = $material->consumptionFor($billableQty);

                // A material whose product was deleted since is skipped rather
                // than blocking the approval — the invoice is the record of the
                // sale, not of the catalogue.
                if ($qty <= 0 || $material->product === null) {
                    continue;
                }

                $this->recordStockMovement->handle(
                    $material->product,
                    StockMovementTypeEnum::SALE_OUT,
                    $qty,
                    [
                        'unit_cost' => $material->product->cost_price,
                        'reference_id' => $invoice->id,
                        'reference_type' => ServiceInvoice::class,
                        // For the report only: the reference remains the invoice, and this says
                        // which of its services consumed.
                        'service_invoice_line_id' => $line->id,
                        'created_by' => $actorId,
                        'notes' => "خامات الفاتورة {$invoice->invoice_number} — {$line->service_name}",
                    ],
                );
            }
        }
    }

    /**
     * Lines whose materials are still to be drawn. Never twice for the same line: by net movements,
     * not their existence — editing an approved invoice returns its materials then issues them
     * again (UpdateServiceInvoiceAction). The line of a product sold as a service is issued at the
     * first payment ($productLinesOnly), so the full approval later does not repeat it.
     *
     * @return SupportCollection<int, ServiceInvoiceLine>
     */
    public function pendingLines(ServiceInvoice $invoice, bool $productLinesOnly = false): SupportCollection
    {
        $drawn = $this->netDrawn($invoice)->pluck('service_invoice_line_id');

        // Movements from before the line column do not say which line was issued — the whole
        // invoice counts as issued.
        if ($drawn->contains(null)) {
            return collect();
        }

        // load, not loadMissing: an edit deletes the lines and rewrites them beneath the loaded
        // relation.
        $invoice->load('lines.branchService.materials.product.unit');

        return $invoice->lines
            ->reject(fn (ServiceInvoiceLine $line) => $drawn->contains($line->id))
            ->when($productLinesOnly, fn ($lines) => $lines->filter(
                fn (ServiceInvoiceLine $line) => $line->branchService?->product_id !== null,
            ))
            ->values()
            ->toBase();
    }

    /**
     * Put back exactly what the invoice drew — read off the movements it wrote,
     * not recomputed from the service definition, so a service whose materials
     * changed in between still balances to zero.
     */
    public function restore(ServiceInvoice $invoice, int $actorId): void
    {
        foreach ($this->netDrawn($invoice) as $movement) {
            /** @var StockMovement $movement */
            if ($movement->product === null) {
                continue;
            }

            $this->recordStockMovement->handle(
                $movement->product,
                StockMovementTypeEnum::RETURN_IN,
                abs((float) $movement->qty),
                [
                    'unit_cost' => $movement->unit_cost,
                    'reference_id' => $invoice->id,
                    'reference_type' => ServiceInvoice::class,
                    'service_invoice_line_id' => $movement->service_invoice_line_id,
                    'created_by' => $actorId,
                    'notes' => "إرجاع خامات الفاتورة {$invoice->invoice_number}",
                ],
            );
        }
    }

    /**
     * What the invoice still holds out of stock, per product and line: its
     * draws net of what already came back. Empty once restored, so neither a
     * second restore nor a second consume repeats itself.
     *
     * @return Collection<int, StockMovement>
     */
    private function netDrawn(ServiceInvoice $invoice): Collection
    {
        return StockMovement::query()
            ->where('reference_type', ServiceInvoice::class)
            ->where('reference_id', $invoice->id)
            ->whereIn('type', [StockMovementTypeEnum::SALE_OUT, StockMovementTypeEnum::RETURN_IN])
            ->select('product_id', 'service_invoice_line_id')
            ->selectRaw('ROUND(SUM(qty), 2) as qty, MAX(unit_cost) as unit_cost')
            ->groupBy('product_id', 'service_invoice_line_id')
            ->havingRaw('ROUND(SUM(qty), 2) < 0')
            ->with('product')
            ->get();
    }
}
