<?php

namespace App\Http\Requests\Report;

use Illuminate\Foundation\Http\FormRequest;

class ExpenseReportFilterRequest extends FormRequest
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
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            // Task 246: "3,7" lists — ResolveReportScope and IdList parse them.
            'branch' => ['nullable', 'string'],
            'category' => ['nullable', 'string'],
            'bank_account' => ['nullable', 'string'],
        ];
    }
}
