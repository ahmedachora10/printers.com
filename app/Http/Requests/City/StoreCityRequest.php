<?php

namespace App\Http\Requests\City;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Task 244: the list is shared and branch managers add to it — so "Riyadh" does not
            // repeat.
            'name' => ['required', 'string', 'max:255', Rule::unique('cities', 'name')],
            'is_active' => ['boolean'],
        ];
    }
}
