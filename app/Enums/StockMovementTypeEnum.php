<?php

namespace App\Enums;

enum StockMovementTypeEnum: string
{
    case PURCHASE_IN = 'purchase_in';
    case SALE_OUT = 'sale_out';
    case RETURN_IN = 'return_in';
    case ADJUSTMENT_IN = 'adjustment_in';
    case ADJUSTMENT_OUT = 'adjustment_out';
    case OPENING_STOCK = 'opening_stock';
    // Transfer between branches: leaves the sender on shipping, enters the receiver on receipt.
    case TRANSFER_OUT = 'transfer_out';
    case TRANSFER_IN = 'transfer_in';
    // Task 276: a decrease through damage or waste — chosen in the stock adjustment dialog and
    // summed in the "damaged quantity".
    case DAMAGE_OUT = 'damage_out';
    // Task 306: takes back part of what was recorded as damaged, and returns it to the stock.
    case DAMAGE_RETURN = 'damage_return';

    public function label(): string
    {
        return match ($this) {
            self::PURCHASE_IN => 'إدخال مشتريات',
            self::SALE_OUT => 'صرف مبيعات',
            self::RETURN_IN => 'إرجاع للمخزون',
            self::ADJUSTMENT_IN => 'تسوية إضافة',
            self::ADJUSTMENT_OUT => 'تسوية خصم',
            self::OPENING_STOCK => 'رصيد افتتاحي',
            self::TRANSFER_OUT => 'نقل إلى فرع',
            self::TRANSFER_IN => 'نقل من فرع',
            self::DAMAGE_OUT => 'تالف / هدر',
            self::DAMAGE_RETURN => 'إنقاص التالف',
        };
    }

    /**
     * Inbound types add stock; outbound types remove it.
     * Quantities are persisted signed so current_stock = SUM(qty).
     */
    public function isInbound(): bool
    {
        return in_array($this, [
            self::PURCHASE_IN,
            self::RETURN_IN,
            self::ADJUSTMENT_IN,
            self::OPENING_STOCK,
            self::TRANSFER_IN,
            self::DAMAGE_RETURN,
        ], true);
    }

    /** @return array<int, string> */
    public static function all(): array
    {
        return array_map(fn ($case) => $case->value, self::cases());
    }
}
