<?php

namespace App\Enums;

/**
 * Quotation statuses — "awaiting approval" and "approved" are the customer's decision, recorded by
 * the employee.
 */
enum QuotationStatusEnum: string
{
    case NEW = 'new';
    case PENDING = 'pending';
    case APPROVED = 'approved';
    case REJECTED = 'rejected';
    case CONVERTED = 'converted';

    public function label(): string
    {
        return match ($this) {
            self::NEW => 'جديد',
            self::PENDING => 'بانتظار اعتماد العميل',
            self::APPROVED => 'معتمد من العميل',
            self::REJECTED => 'مرفوض',
            self::CONVERTED => 'تم تحويله إلى فاتورة',
        };
    }
}
