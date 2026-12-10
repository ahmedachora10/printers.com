<?php

namespace App\Http\Requests\ProductMaster;

use Illuminate\Foundation\Http\FormRequest;

class StoreProductMasterImagesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'images' => ['required', 'array', 'min:1', 'max:10'],
            'images.*' => ['image', 'max:4096'],
        ];
    }
}
