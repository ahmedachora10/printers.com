<?php

namespace App\Support;

/**
 * The comparison key for Arabic names — the same name typed with an extra space, or with ta marbuta
 * versus ha, is one name. Read by the duplicate card prevention and the merging of existing
 * products.
 */
final class ArabicName
{
    public static function normalize(?string $name): string
    {
        $name = mb_strtolower(trim((string) $name));
        // Diacritics and elongation do not change the name.
        $name = preg_replace('/[\x{064B}-\x{0652}\x{0640}]/u', '', $name);
        $name = strtr($name, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه', 'ى' => 'ي']);

        return preg_replace('/\s+/u', ' ', $name);
    }
}
