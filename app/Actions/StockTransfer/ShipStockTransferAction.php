<?php

namespace App\Actions\StockTransfer;

use App\Actions\StockMovement\RecordStockMovementAction;
use App\Enums\StockMovementTypeEnum;
use App\Enums\StockTransferStatusEnum;
use App\Models\Product;
use App\Models\StockTransfer;
use App\Models\StockTransferLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الخطوة 2 — المرسل يعتمد ويسلّم بالكميات المتوفرة (قد تقلّ عن المطلوب): تخرج
 * من مخزونه بتكلفته وتصير «قيد النقل» — لا تدخل رصيد المستلم حتى يعتمد استلامها.
 */
class ShipStockTransferAction
{
    public function __construct(private readonly RecordStockMovementAction $record) {}

    /** @param  array<int, float>  $shippedById  line id => الكمية المسلَّمة */
    public function handle(StockTransfer $transfer, array $shippedById, int $userId): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $shippedById, $userId) {
            $transfer = StockTransfer::query()->lockForUpdate()->findOrFail($transfer->id);

            if ($transfer->status !== StockTransferStatusEnum::REQUESTED) {
                throw ValidationException::withMessages(['lines' => 'هذا الطلب لم يعد بانتظار التسليم.']);
            }

            $lines = $transfer->lines()->get();
            $stock = Product::query()->whereIn('id', $lines->pluck('from_product_id'))->lockForUpdate()->get()->keyBy('id');

            foreach ($lines as $line) {
                /** @var StockTransferLine $line */
                $qty = round((float) ($shippedById[$line->id] ?? 0), 2);
                $product = $stock[$line->from_product_id];

                if ($qty > (float) $product->current_stock) {
                    throw ValidationException::withMessages([
                        "lines.{$line->id}" => "المتوفر من «{$product->name}» {$product->current_stock} فقط.",
                    ]);
                }

                $line->update(['shipped_qty' => $qty, 'unit_cost' => $product->cost_price]);

                if ($qty > 0) {
                    $this->record->handle($product, StockMovementTypeEnum::TRANSFER_OUT, $qty, [
                        'unit_cost' => $product->cost_price,
                        'reference_id' => $transfer->id,
                        'reference_type' => StockTransfer::class,
                        'notes' => "نقل {$transfer->transfer_number}",
                        'created_by' => $userId,
                    ]);
                }
            }

            $transfer->update(['status' => StockTransferStatusEnum::IN_TRANSIT, 'shipped_by' => $userId, 'shipped_at' => now()]);

            return $transfer;
        });
    }
}
