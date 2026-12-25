<?php

namespace App\Http\Requests\ProductUnit;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Add or rename a unit of measure — the name is unique among units. */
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
