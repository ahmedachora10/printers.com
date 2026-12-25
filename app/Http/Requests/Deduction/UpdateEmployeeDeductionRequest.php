<?php

namespace App\Http\Requests\Deduction;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Task 126 — editing a recorded entry. The same rules as `Store` except `user_id`: the employee
 * deducted from does not change, since changing them moves money from one person's account to
 * another's — the right way is a deletion and a new entry. `deducted_at` was added because it is
 * something that does get corrected.
 */
class UpdateEmployeeDeductionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'numeric', 'gt:0'],
            'deduction_reason_id' => ['required', 'integer', 'exists:deduction_reasons,id'],
            'reason_note' => ['required', 'string', 'max:255'],
            'deducted_at' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'amount' => 'القيمة',
            'deduction_reason_id' => 'السبب',
            'reason_note' => 'شرح السبب',
            'deducted_at' => 'التاريخ',
            'notes' => 'الملاحظات',
        ];
    }
}
