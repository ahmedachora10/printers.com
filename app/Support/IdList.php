<?php

namespace App\Support;

/**
 * تاسك 246: قيمة فلتر متعدد الاختيار — «3,7» من الواجهة، أو مصفوفة، أو معرّف
 * واحد (الروابط المحفوظة) — إلى قائمة معرّفات. فارغة = الكل؛ وما ليس رقماً يُسقَط.
 */
class IdList
{
    /** @return list<int> */
    public static function parse(mixed $raw): array
    {
        $values = is_array($raw) ? $raw : explode(',', (string) $raw);

        return array_values(array_unique(array_map('intval', array_filter($values, fn ($v) => is_numeric(trim((string) $v))))));
    }
}
