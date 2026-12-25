<?php

namespace App\Enums;

enum IncentiveBonusTypeEnum: string
{
    case Fixed = 'fixed';
    case Percentage = 'percentage';

    public function label(): string
    {
        return match ($this) {
            self::Fixed => 'مبلغ ثابت',
            // Task 73: the percentage is measured on the target, not on achieved sales.
            self::Percentage => 'نسبة من الهدف',
        };
    }
}
