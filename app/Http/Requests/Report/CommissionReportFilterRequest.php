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
            // Task 246: "3,7" — IdList parses it in the controller.
            'employee' => ['nullable', 'string'],
            'branch' => ['nullable', 'string'],
            'status' => ['nullable', 'in:all,paid,pending,returned'],
        ];
    }
}
