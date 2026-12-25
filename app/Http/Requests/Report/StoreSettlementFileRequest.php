<?php

namespace App\Http\Requests\Report;

use Illuminate\Foundation\Http\FormRequest;

/** Task 122 — the network balance file of one day and branch. */
class StoreSettlementFileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Anyone but a super admin is pinned to their branch in the controller whatever they
            // send.
            'branch' => ['nullable', 'integer', 'exists:branches,id'],
            'date' => ['required', 'date'],
            // Bank files have no unified format: a document, an image or a spreadsheet.
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp,xlsx,xls,csv', 'max:10240'],
        ];
    }
}
