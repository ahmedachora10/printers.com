<?php

namespace App\Http\Requests\Product;

use Illuminate\Foundation\Http\FormRequest;

class SellProductAsServiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // The employees' commission rate on the product — of the profit, and still editable per
            // employee. Empty (Task 277) = each employee's base commission, as when attaching a
            // service.
            'commission_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ];
    }
}
