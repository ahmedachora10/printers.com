<?php

namespace App\Actions\StockTransfer;

use App\Actions\Product\CreateProductAction;
use App\Actions\StockMovement\RecordStockMovementAction;
use App\Enums\StockMovementTypeEnum;
use App\Enums\StockTransferStatusEnum;
use App\Models\Product;
use App\Models\StockTransfer;
use App\Models\StockTransferLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Step 4 — the receiver approves what actually arrived, and it enters their stock at the sender's
 * cost. Whatever is short of the shipped quantity (lost or damaged) is recorded as waste on the
 * line with its note: it left the sender and enters no one. An item not linked to the receiving
 * branch has its card linked to it here at the sender's price.
 */
class ReceiveStockTransferAction
{
    public function __construct(
        private readonly RecordStockMovementAction $record,
        private readonly CreateProductAction $createProduct,
    ) {}

    /** @param  array<int, array{received_qty: float, note?: string|null}>  $receivedById */
    public function handle(StockTransfer $transfer, array $receivedById, int $userId): void
    {
        DB::transaction(function () use ($transfer, $receivedById, $userId) {
            $transfer = StockTransfer::query()->lockForUpdate()->findOrFail($transfer->id);

            if ($transfer->status !== StockTransferStatusEnum::IN_TRANSIT) {
                throw ValidationException::withMessages(['lines' => 'هذا النقل ليس قيد النقل.']);
            }

            foreach ($transfer->lines()->with('fromProduct')->get() as $line) {
                /** @var StockTransferLine $line */
                $shipped = (float) $line->shipped_qty;
                $received = round((float) ($receivedById[$line->id]['received_qty'] ?? 0), 2);

                $line->fill([
                    'received_qty' => $received,
                    'lost_qty' => round($shipped - $received, 2),
                    'note' => $receivedById[$line->id]['note'] ?? null,
                ]);

                if ($received > 0) {
                    $product = $this->destination($line, $transfer->to_branch_id);
                    $line->to_product_id = $product->id;

                    $this->record->handle($product, StockMovementTypeEnum::TRANSFER_IN, $received, [
                        'unit_cost' => $line->unit_cost,
                        'reference_id' => $transfer->id,
                        'reference_type' => StockTransfer::class,
                        'notes' => "نقل {$transfer->transfer_number}",
                        'created_by' => $userId,
                    ]);
                }

                $line->save();
            }

            $transfer->update(['status' => StockTransferStatusEnum::RECEIVED, 'received_by' => $userId, 'received_at' => now()]);
        });
    }

    private function destination(StockTransferLine $line, int $branchId): Product
    {
        $existing = Product::withTrashed()->where('product_master_id', $line->product_master_id)->where('branch_id', $branchId)->first();

        if ($existing?->trashed()) {
            $existing->restore();
        }

        return $existing ?? $this->createProduct->handle([
            'product_master_id' => $line->product_master_id,
            ...$line->fromProduct->only(['cost_price', 'selling_price', 'price_tiers']),
            'is_active' => true,
        ], [$branchId])->first();
    }
}
