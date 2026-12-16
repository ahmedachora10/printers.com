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
            // نسبة عمولة الموظفين على المنتج — من الربح، وتبقى قابلةً للتعديل لكل موظف.
            // فارغة (تاسك 277) = عمولة كل موظف الأساسية، كما عند ربط خدمة.
            'commission_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ];
    }
}
