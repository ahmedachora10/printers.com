<?php

namespace App\Http\Requests\Deduction;

use Illuminate\Foundation\Http\FormRequest;

class StoreEmployeeDeductionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'deduction_reason_id' => ['required', 'integer', 'exists:deduction_reasons,id'],
            // Task 253: the explanation is mandatory with every reason, at the client's request.
            'reason_note' => ['required', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'user_id' => 'الموظف',
            'amount' => 'القيمة',
            'deduction_reason_id' => 'السبب',
            'reason_note' => 'شرح السبب',
            'notes' => 'الملاحظات',
        ];
    }
}
