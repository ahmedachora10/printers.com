<?php

namespace App\Actions\ServiceInvoice;

use App\Models\BranchService;
use App\Models\BranchServiceMaterial;
use App\Models\Product;
use App\Models\ServiceInvoiceLine;
use App\Support\MaterialsRequirement;

/**
 * Computes the stock materials that service lines need and compares them with what is available.
 *
 * The formula is not here: the line reads its own billed quantity
 * (`ServiceInvoiceLine::billableQty`), and the material row computes its quantity
 * (`BranchServiceMaterial::consumptionFor`) with its waste — so what is shown here is exactly what
 * ConsumeServiceMaterialsAction deducts on approval, not a parallel computation bound to drift.
 *
 * Available is `products.current_stock` — a real column updated by the stock movement hook after
 * every write, so no sub-SUM over the ledger is needed.
 */
class ResolveMaterialsRequirementAction
{
    /**
     * The needs of an existing invoice's lines — called before issuing with exactly what will be
     * issued (`ConsumeServiceMaterialsAction::pendingLines`), so a line issued with the deposit is
     * not counted again on approval.
     *
     * @param  iterable<ServiceInvoiceLine>  $lines
     */
    public function forInvoiceLines(iterable $lines): MaterialsRequirement
    {
        $demand = [];

        foreach ($lines as $line) {
            /** @var ServiceInvoiceLine $line */
            $billableQty = $line->billableQty();

            foreach ($line->branchService?->materials ?? [] as $material) {
                /** @var BranchServiceMaterial $material */
                $this->add($demand, $material, $billableQty);
            }
        }

        return $this->build($demand);
    }

    /**
     * The needs of a cart not saved yet: raw lines from the POS.
     *
     * @param  list<array{branch_service_id: int, billable_qty: float}>  $lines
     */
    public function forLines(array $lines): MaterialsRequirement
    {
        $serviceIds = array_values(array_unique(array_column($lines, 'branch_service_id')));

        if ($serviceIds === []) {
            return MaterialsRequirement::empty();
        }

        $services = BranchService::query()
            ->whereIn('id', $serviceIds)
            ->with('materials.product.unit')
            ->get()
            ->keyBy('id');

        $demand = [];

        foreach ($lines as $line) {
            $service = $services->get($line['branch_service_id']);

            foreach ($service?->materials ?? [] as $material) {
                /** @var BranchServiceMaterial $material */
                $this->add($demand, $material, (float) $line['billable_qty']);
            }
        }

        return $this->build($demand);
    }

    /**
     * Adds one material's need to its product's total. A material whose product was deleted is
     * ignored here as the deduction ignores it — an invoice is a sales record, not a catalogue
     * record.
     *
     * @param  array<int, array{product: Product, required: float}>  $demand
     */
    private function add(array &$demand, BranchServiceMaterial $material, float $billableQty): void
    {
        $qty = $material->consumptionFor($billableQty);

        if ($qty <= 0 || $material->product === null) {
            return;
        }

        $productId = $material->product->id;

        $demand[$productId] ??= ['product' => $material->product, 'required' => 0.0];
        $demand[$productId]['required'] += $qty;
    }

    /** @param array<int, array{product: Product, required: float}> $demand */
    private function build(array $demand): MaterialsRequirement
    {
        $rows = collect($demand)
            ->map(function (array $row): array {
                $required = round($row['required'], 2);
                $available = round((float) $row['product']->current_stock, 2);

                return [
                    'productId' => $row['product']->id,
                    'name' => $row['product']->name,
                    'unitName' => $row['product']->unit?->name,
                    'required' => $required,
                    'available' => $available,
                    'shortage' => round(max(0, $required - $available), 2),
                ];
            })
            ->sortByDesc('shortage')
            ->values();

        return new MaterialsRequirement($rows);
    }
}
