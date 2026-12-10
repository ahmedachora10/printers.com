<?php

namespace App\Http\Requests\Report;

use Illuminate\Foundation\Http\FormRequest;

class CommissionReportFilterRequest extends FormRequest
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
            // تاسك 246: «3,7» — IdList يحلّلها في المتحكّم.
            'employee' => ['nullable', 'string'],
            'branch' => ['nullable', 'string'],
            'status' => ['nullable', 'in:all,paid,pending,returned'],
        ];
    }
}
