<?php

namespace App\Http\Requests\Deduction;

use App\Models\DeductionReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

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
            // «حالات أخرى» بلا شرح ليست سبباً — نصّ العميل يطلب السبب والقيمة معاً.
            'reason_note' => [
                Rule::requiredIf(fn () => (bool) DeductionReason::whereKey($this->integer('deduction_reason_id'))->value('requires_note')),
                'nullable',
                'string',
                'max:255',
            ],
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
