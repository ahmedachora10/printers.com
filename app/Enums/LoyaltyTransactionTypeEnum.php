<?php

namespace App\Enums;

enum LoyaltyTransactionTypeEnum: string
{
    case Earn = 'earn';
    case Redeem = 'redeem';
    case ManualAdjust = 'manual_adjust';
    case Expire = 'expire';
    // Revising or undoing a refund: points taken back are returned (positive) or restored ones
    // deducted again (negative). A separate type because "manual adjustment" tells taking back from
    // restoring by its sign.
    case RefundReversal = 'refund_reversal';

    public function label(): string
    {
        return match ($this) {
            self::Earn => 'اكتساب',
            self::Redeem => 'استبدال',
            self::ManualAdjust => 'تعديل يدوي',
            self::Expire => 'انتهاء صلاحية',
            self::RefundReversal => 'تراجع عن مرتجع',
        };
    }

    /** @return array<int, string> */
    public static function all(): array
    {
        return array_map(fn ($case) => $case->value, self::cases());
    }
}
