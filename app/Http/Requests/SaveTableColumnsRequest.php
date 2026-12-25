<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Task 275: the user's own table column settings — the full order and which are hidden. */
class SaveTableColumnsRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'table' => ['required', Rule::in(['products'])],
            'order' => ['present', 'array', 'max:50'],
            'order.*' => ['string', 'max:50'],
            'hidden' => ['present', 'array', 'max:50'],
            'hidden.*' => ['string', 'max:50'],
        ];
    }
}
