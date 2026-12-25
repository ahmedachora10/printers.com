<?php

namespace App\Enums;

enum ServicePricingTypeEnum: string
{
    case Unit = 'unit';
    case Sqm = 'sqm';
    case Linear = 'linear';

    public function label(): string
    {
        return match ($this) {
            self::Unit => 'بالوحدة',
            self::Sqm => 'بالمتر المربع',
            self::Linear => 'بالمتر الطولي',
        };
    }

    /**
     * A pricing that measures dimensions rather than counting pieces — so its price is per unit of
     * measure (Tasks 55 and 80), its material cost is per the same unit (Task 63), and its limits
     * measure it (Task 64). The two cases differ by one dimension: square multiplies two sizes,
     * linear measures one.
     */
    public function isMeasured(): bool
    {
        return $this !== self::Unit;
    }

    /**
     * The pricing type from a text in an Excel sheet — the Arabic label or the enum value itself.
     * null when the text matches no type.
     */
    public static function fromLabel(string $raw): ?self
    {
        $raw = trim($raw);

        return match ($raw) {
            'بالوحدة', 'وحدة', 'بالقطعة', 'قطعة' => self::Unit,
            'بالمتر المربع', 'المتر المربع', 'متر مربع' => self::Sqm,
            // Task 80: the third unit of measure — one dimension, not two.
            'بالمتر الطولي', 'المتر الطولي', 'متر طولي', 'طولي' => self::Linear,
            default => self::tryFrom(mb_strtolower($raw)),
        };
    }

    /** The unit suffix as written next to a number — square meter, meter, or nothing. */
    public function unitSuffix(): string
    {
        return match ($this) {
            self::Unit => '',
            self::Sqm => 'م²',
            self::Linear => 'م',
        };
    }
}
