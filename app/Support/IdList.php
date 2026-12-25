<?php

namespace App\Support;

/**
 * Task 246: a multi-select filter's value — "3,7" from the UI, an array, or a single id (saved
 * links) — into a list of ids. Empty = all; and whatever is not a number is dropped.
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
