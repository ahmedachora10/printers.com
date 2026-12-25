<?php

namespace App\Http\Requests\Report;

use Illuminate\Foundation\Http\FormRequest;

class AgentCommissionReportFilterRequest extends FormRequest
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
            // Task 233: "3,7" — ResolveReportScope parses it and pins anyone but a super admin to
            // their branch.
            'branch' => ['nullable', 'string'],
            // Task 246: two "3,7" lists — IdList parses them.
            'agent' => ['nullable', 'string'],
            'user' => ['nullable', 'string'],
        ];
    }
}
