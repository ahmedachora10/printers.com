<?php

namespace App\Http\Requests\Quotation;

use Illuminate\Foundation\Http\FormRequest;

class RejectQuotationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        // The reason is optional: given if the employee learned it from the customer.
        return ['reason' => ['nullable', 'string', 'max:1000']];
    }
}
