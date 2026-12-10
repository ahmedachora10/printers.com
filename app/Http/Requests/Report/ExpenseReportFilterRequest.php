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
            // تاسك 246: قوائم «3,7» — ResolveReportScope وIdList يحلّلانها.
            'branch' => ['nullable', 'string'],
            'category' => ['nullable', 'string'],
            'bank_account' => ['nullable', 'string'],
        ];
    }
}
