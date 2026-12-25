<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A Saudi mobile 05XXXXXXXX or an international number with its country code (+923029216123) —
 * without spaces. The request passes the value through Customer::normalizePhone() before
 * validation, so spaces, +966 and 00 are accepted on input.
 */
class PhoneNumber implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! preg_match('/^(05\d{8}|\+[1-9]\d{7,14})$/', $value)) {
            $fail('رقم الجوال غير صالح: جوال سعودي 05XXXXXXXX، أو رقم دولي يبدأ بـ + ورمز الدولة.');
        }
    }
}
