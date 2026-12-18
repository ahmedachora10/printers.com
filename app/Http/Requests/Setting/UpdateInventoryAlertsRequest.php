<?php

namespace App\Http\Requests\Setting;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateInventoryAlertsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'min_stock_alert_threshold' => ['required', 'integer', 'min:0'],
            'stock_warning_pct' => [Rule::excludeIf(! $this->user()->roleName->isSuperAdmin()), 'required', 'numeric', 'min:0', 'max:1000'],
        ];
    }
}
