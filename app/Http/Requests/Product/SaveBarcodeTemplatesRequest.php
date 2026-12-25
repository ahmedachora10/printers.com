<?php

namespace App\Http\Requests\Product;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Task 273: saved barcode label templates (answers 17/12) — the whole list on every save. */
class SaveBarcodeTemplatesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->roleName->isSuperAdmin() || $this->user()->roleName->isBranchAdmin();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'templates' => ['present', 'array', 'max:30'],
            'templates.*.name' => ['required', 'string', 'max:50'],
            'templates.*.width' => ['required', 'numeric', 'between:10,210'],
            'templates.*.height' => ['required', 'numeric', 'between:10,297'],
            'templates.*.paper' => ['required', Rule::in(['label', 'a4'])],
        ];
    }
}
