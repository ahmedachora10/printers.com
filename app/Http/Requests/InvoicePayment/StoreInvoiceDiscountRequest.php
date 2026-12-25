<?php

namespace App\Http\Requests\InvoicePayment;

use Illuminate\Foundation\Http\FormRequest;

/**
 * An extra discount without a payment. A negative one corrects an earlier discount; the real limits
 * (below the total, above the collected amount) are checked by ApplyInvoiceDiscountAction on a
 * locked row.
 */
class StoreInvoiceDiscountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'numeric', 'not_in:0', 'between:-99999999.99,99999999.99'],
            'confirm_materials_shortage' => ['nullable', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['amount' => 'أدخل مبلغ الخصم.'];
    }
}
