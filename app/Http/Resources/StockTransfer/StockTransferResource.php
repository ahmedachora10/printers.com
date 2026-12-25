<?php

namespace App\Http\Resources\StockTransfer;

use App\Models\StockTransfer;
use App\Models\StockTransferLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * @mixin StockTransfer
 */
class StockTransferResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $at = fn ($date) => $date?->format('d/m/Y H:i');

        return [
            'id' => $this->id,
            'number' => $this->transfer_number,
            'fromBranchName' => $this->fromBranch?->name,
            'toBranchName' => $this->toBranch?->name,
            'status' => $this->status->value,
            'statusLabel' => $this->status->label(),
            'notes' => $this->notes,
            // The log: who did what and when (answers 10 December — oversight and follow-up).
            'requestedByName' => $this->requestedBy?->name,
            'requestedAt' => $at($this->created_at),
            'shippedByName' => $this->shippedBy?->name,
            'shippedAt' => $at($this->shipped_at),
            'rejectedByName' => $this->rejectedBy?->name,
            'rejectedAt' => $at($this->rejected_at),
            'rejectionReason' => $this->rejection_reason,
            'receivedByName' => $this->receivedBy?->name,
            'receivedAt' => $at($this->received_at),
            'cancelledAt' => $at($this->cancelled_at),
            'lines' => $this->lines->map(fn (StockTransferLine $line) => [
                'id' => $line->id,
                'name' => $line->master?->name,
                'sku' => $line->master?->sku,
                'available' => (float) $line->fromProduct?->current_stock,
                'requestedQty' => $line->requested_qty,
                'shippedQty' => $line->shipped_qty,
                'receivedQty' => $line->received_qty,
                'lostQty' => $line->lost_qty,
                'note' => $line->note,
            ])->values(),
            'canShip' => Gate::allows('ship', $this->resource),
            'canReceive' => Gate::allows('receive', $this->resource),
            'canCancel' => Gate::allows('cancel', $this->resource),
        ];
    }
}
