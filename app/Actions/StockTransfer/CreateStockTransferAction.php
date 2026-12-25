<?php

namespace App\Actions\StockTransfer;

use App\Enums\StockTransferStatusEnum;
use App\Models\Product;
use App\Models\StockTransfer;
use Illuminate\Support\Facades\DB;

/** Step 1 — the receiving branch requests items and quantities from another branch. */
class CreateStockTransferAction
{
    /** @param  array{from_branch_id: int, to_branch_id: int, notes?: string|null, lines: list<array{product_id: int, qty: float}>}  $data */
    public function handle(array $data, int $userId): StockTransfer
    {
        return DB::transaction(function () use ($data, $userId) {
            $seq = StockTransfer::query()->where('to_branch_id', $data['to_branch_id'])->lockForUpdate()->count() + 1;

            $transfer = StockTransfer::create([
                'transfer_number' => sprintf('TR-%03d-%05d', $data['to_branch_id'], $seq),
                'from_branch_id' => $data['from_branch_id'],
                'to_branch_id' => $data['to_branch_id'],
                'status' => StockTransferStatusEnum::REQUESTED,
                'notes' => $data['notes'] ?? null,
                'requested_by' => $userId,
            ]);

            $products = Product::query()->whereIn('id', array_column($data['lines'], 'product_id'))->get()->keyBy('id');

            foreach ($data['lines'] as $line) {
                $transfer->lines()->create([
                    'product_master_id' => $products[$line['product_id']]->product_master_id,
                    'from_product_id' => $line['product_id'],
                    'requested_qty' => round((float) $line['qty'], 2),
                ]);
            }

            return $transfer;
        });
    }
}
