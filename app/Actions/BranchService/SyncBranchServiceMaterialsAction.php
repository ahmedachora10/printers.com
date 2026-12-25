<?php

namespace App\Actions\BranchService;

use App\Models\BranchService;
use Illuminate\Support\Facades\DB;

/**
 * Sets a branch service's stock materials to exactly the submitted list (Task 50): what arrives is
 * updated or created, what does not is deleted. Deleting here never touches the stock movements
 * already written — that table is insert-only, and what was consumed yesterday stays recorded as it
 * happened.
 */
class SyncBranchServiceMaterialsAction
{
    /** @param list<array{product_id: int, qty_per_unit: float, waste_pct: float}> $materials */
    public function handle(BranchService $branchService, array $materials): void
    {
        DB::transaction(function () use ($branchService, $materials): void {
            $keptProductIds = [];

            foreach ($materials as $material) {
                $branchService->materials()->updateOrCreate(
                    ['product_id' => $material['product_id']],
                    [
                        'qty_per_unit' => round((float) $material['qty_per_unit'], 2),
                        'waste_pct' => round((float) $material['waste_pct'], 2),
                    ],
                );

                $keptProductIds[] = $material['product_id'];
            }

            $branchService->materials()
                ->when($keptProductIds !== [], fn ($q) => $q->whereNotIn('product_id', $keptProductIds))
                ->delete();
        });
    }
}
