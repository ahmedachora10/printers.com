<?php

namespace App\Enums;

enum LoyaltyTransactionTypeEnum: string
{
    case Earn = 'earn';
    case Redeem = 'redeem';
    case ManualAdjust = 'manual_adjust';
    case Expire = 'expire';
    // تعديل مرتجع أو التراجع عنه: نقاطٌ مسحوبة تعود (موجب) أو مستردّة تُعاد خصماً (سالب).
    // نوعٌ مستقل لأن «التعديل اليدوي» يفرز السحب من الاسترداد بإشارته.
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
