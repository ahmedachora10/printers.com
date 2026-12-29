<?php

namespace App\Http\Resources\StockMovement;

use App\Enums\InvoiceTypeEnum;
use App\Enums\StockMovementTypeEnum;
use App\Models\ProductInvoice;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\Refund;
use App\Models\ServiceInvoice;
use App\Models\StockMovement;
use App\Models\StockReconciliation;
use App\Models\StockTransfer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin StockMovement
 */
class StockMovementResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'productId' => $this->product_id,
            'productName' => $this->product?->name,
            'sku' => $this->product?->sku,
            'type' => $this->type->value,
            'typeLabel' => $this->type->label(),
            'qty' => $this->qty,
            // Task 271: the balance after the movement — a running total from
            // StockMovementController::index (before = after − quantity).
            'balanceAfter' => (float) $this->balance_after,
            // Task 312: the number alone for a products manager — most of these pages are closed to them.
            'document' => ($document = $this->document()) && $request->user()->managesProducts()
                ? [...$document, 'url' => null]
                : $document,
            // Task 313: the other side of a transfer — where it came from, or where it went.
            'transferBranch' => match ($this->type) {
                StockMovementTypeEnum::TRANSFER_IN => $this->reference?->fromBranch?->name,
                StockMovementTypeEnum::TRANSFER_OUT => $this->reference?->toBranch?->name,
                default => null,
            },
            'unitCost' => $this->unit_cost !== null && $request->user()->seesProductCosts() ? (float) $this->unit_cost : null,
            'notes' => $this->notes,
            'createdByName' => $this->creator?->name,
            'createdAt' => $this->created_at->format('d/m/Y H:i'),
        ];
    }

    /**
     * The document's number, and its link if it has a page. A (soft) deleted document is not loaded
     * and stays without a number.
     *
     * @return array{label: string, url: string|null}|null
     */
    private function document(): ?array
    {
        $ref = $this->reference;

        return match (true) {
            $ref instanceof ProductInvoice => ['label' => $ref->invoice_number, 'url' => route('invoices.show', ['type' => InvoiceTypeEnum::PRODUCT->value, 'id' => $ref->id])],
            $ref instanceof ServiceInvoice => ['label' => $ref->invoice_number, 'url' => route('invoices.show', ['type' => InvoiceTypeEnum::SERVICE->value, 'id' => $ref->id])],
            $ref instanceof PurchaseOrder => ['label' => $ref->po_number, 'url' => route('inventory.purchase-orders.show', $ref)],
            $ref instanceof StockReconciliation => ['label' => 'جرد #'.$ref->id, 'url' => route('inventory.stock-reconciliations.show', $ref)],
            $ref instanceof StockTransfer => ['label' => $ref->transfer_number, 'url' => null],
            $ref instanceof Refund => ['label' => $ref->notice_number, 'url' => null],
            $ref instanceof PurchaseRequest => ['label' => 'طلب شراء #'.$ref->id, 'url' => null],
            default => null,
        };
    }
}
