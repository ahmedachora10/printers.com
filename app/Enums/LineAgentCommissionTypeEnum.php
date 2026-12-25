<?php

namespace App\Enums;

enum LineAgentCommissionTypeEnum: string
{
    case Percentage = 'percentage';
    case Fixed = 'fixed';
    /**
     * Per unit of measure: a square meter for a square service, a linear meter for a linear one
     * (Task 80). The stored value stays `per_sqm`, so what was sold is not rewritten.
     */
    case PerSqm = 'per_sqm';

    public function label(): string
    {
        return match ($this) {
            self::Percentage => 'نسبة مئوية',
            self::Fixed => 'مبلغ ثابت',
            self::PerSqm => 'لكل وحدة قياس',
        };
    }
}
