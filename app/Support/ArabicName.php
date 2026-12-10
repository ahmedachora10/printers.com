<?php

namespace App\Support;

/**
 * مفتاح مقارنة الأسماء العربية — «كوب مطبوع» و«كوب  مطبوع» و«كوب مطبوعة» قبل
 * التاء المربوطة… كلها اسمٌ واحد. يقرؤه منع تكرار البطاقات ودمج المنتجات القائمة.
 */
final class ArabicName
{
    public static function normalize(?string $name): string
    {
        $name = mb_strtolower(trim((string) $name));
        // التشكيل والتطويل لا يغيّران الاسم.
        $name = preg_replace('/[\x{064B}-\x{0652}\x{0640}]/u', '', $name);
        $name = strtr($name, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه', 'ى' => 'ي']);

        return preg_replace('/\s+/u', ' ', $name);
    }
}
