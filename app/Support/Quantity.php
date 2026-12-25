<?php

namespace App\Support;

/**
 * Stock quantities are decimal since Task 51, and most are whole numbers in practice (3 pieces, not
 * 3.00). This formatter writes the number as it is read: it drops trailing zeros and keeps the
 * fraction when it means something — so it says "3", "0.5" and "12.25", not "3.00".
 */
class Quantity
{
    public static function format(float|int|string|null $qty): string
    {
        $value = round((float) $qty, 2);

        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
