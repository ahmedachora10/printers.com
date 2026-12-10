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
     * تسعيرٌ يقيس مقاساً لا يعدّ قطعاً — فسعره سعرُ وحدة قياس (تاسك 55 و80)،
     * وتكلفة خامته للوحدة نفسها (تاسك 63)، وحدّاه يقيسانها (تاسك 64).
     * والفرق بين الحالتين بُعدٌ واحد: المربع يضرب مقاسين والطولي يقيس مقاساً.
     */
    public function isMeasured(): bool
    {
        return $this !== self::Unit;
    }

    /**
     * نوع التسعير من نصٍّ في ورقة Excel — التسمية العربية أو قيمة الـenum نفسها.
     * null حين لا يقابل النصُّ نوعاً.
     */
    public static function fromLabel(string $raw): ?self
    {
        $raw = trim($raw);

        return match ($raw) {
            'بالوحدة', 'وحدة', 'بالقطعة', 'قطعة' => self::Unit,
            'بالمتر المربع', 'المتر المربع', 'متر مربع' => self::Sqm,
            // تاسك 80: وحدة القياس الثالثة — بُعدٌ واحد لا بُعدان.
            'بالمتر الطولي', 'المتر الطولي', 'متر طولي', 'طولي' => self::Linear,
            default => self::tryFrom(mb_strtolower($raw)),
        };
    }

    /** لاحقة وحدة القياس كما تُكتب بجانب رقم — «م²» أو «م» أو لا شيء. */
    public function unitSuffix(): string
    {
        return match ($this) {
            self::Unit => '',
            self::Sqm => 'م²',
            self::Linear => 'م',
        };
    }
}
