<?php

namespace App\Http\Requests\ProductUnit;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** إضافة وحدة قياس أو إعادة تسميتها — الاسم فريد بين الوحدات. */
class SaveProductUnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100', Rule::unique('product_units', 'name')->ignore($this->route('productUnit'))],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['name' => 'اسم الوحدة'];
    }
}
