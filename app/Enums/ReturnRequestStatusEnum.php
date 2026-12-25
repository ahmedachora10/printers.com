<?php

namespace App\Enums;

/** Task 135 — approval and execution are one click, so there is no intermediate "approved" status. */
enum ReturnRequestStatusEnum: string
{
    case PENDING = 'pending';
    case COMPLETED = 'completed';
    case REJECTED = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'تحت المراجعة',
            self::COMPLETED => 'تم الاسترجاع',
            self::REJECTED => 'مرفوض',
        };
    }
}
