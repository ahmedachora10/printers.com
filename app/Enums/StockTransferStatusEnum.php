<?php

namespace App\Enums;

enum StockTransferStatusEnum: string
{
    case REQUESTED = 'requested';
    case IN_TRANSIT = 'in_transit';
    case RECEIVED = 'received';
    case REJECTED = 'rejected';
    case CANCELLED = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::REQUESTED => 'بانتظار المرسل',
            self::IN_TRANSIT => 'قيد النقل',
            self::RECEIVED => 'مستلَم',
            self::REJECTED => 'مرفوض',
            self::CANCELLED => 'ملغى',
        };
    }
}
