<?php

namespace App\Http\Resources\PurchaseRequest;

use App\Models\PurchaseRequestLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PurchaseRequestLine
 *
 * Task 89: a line carries two facts — what the employee requested and what the manager approved.
 * The old keys (itemName/qty/estimatedUnitCost) remain the **effective** ones as read before the
 * fix, with both sides added explicitly so the screen shows them next to each other.
 */
class PurchaseRequestLineResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $approvedName = $this->whenLoaded('approvedProduct', fn () => $this->approvedProduct?->name);

        return [
            'id' => $this->id,
            'productId' => $this->effectiveProductId(),
            // Effective: the decision if there is one, otherwise the request.
            'itemName' => $this->approved_product_id !== null && is_string($approvedName)
                ? $approvedName
                : $this->item_name,
            'sku' => $this->whenLoaded('product', fn () => $this->product?->sku),
            'qty' => $this->effectiveQty(),
            'isSqm' => $this->effectiveIsSqm(),
            'estimatedUnitCost' => $this->effectiveUnitCost(),
            'estimatedSubtotal' => $this->effectiveQty() * ($this->effectiveUnitCost() ?? 0),
            'notes' => $this->notes,

            // ── What the employee requested, as written ───────────────
            'requestedItemName' => $this->item_name,
            'requestedQty' => (float) $this->qty,
            'requestedIsSqm' => (bool) $this->is_sqm,
            'requestedUnitCost' => $this->estimated_unit_cost !== null ? (float) $this->estimated_unit_cost : null,
            'requestedSku' => $this->whenLoaded('product', fn () => $this->product?->sku),

            // ── What the manager approved ────────────────────────────
            'approvedProductId' => $this->approved_product_id,
            'approvedProductName' => $approvedName,
            'approvedSku' => $this->whenLoaded('approvedProduct', fn () => $this->approvedProduct?->sku),
            'approvedQty' => $this->approved_qty !== null ? (float) $this->approved_qty : null,
            'approvedIsSqm' => $this->approved_is_sqm !== null ? (bool) $this->approved_is_sqm : null,
            'approvedUnitCost' => $this->approved_unit_cost !== null ? (float) $this->approved_unit_cost : null,
            'wasSettled' => $this->wasSettled(),
        ];
    }
}
