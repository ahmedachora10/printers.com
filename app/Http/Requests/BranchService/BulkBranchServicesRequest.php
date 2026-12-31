<?php

namespace App\Http\Requests\BranchService;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * One action on the selected branch services. Authorization is per row, in the controller
 * (BranchServicePolicy::update).
 */
class BulkBranchServicesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $isPct = in_array($this->input('action'), ['commission', 'discount'], true);

        return [
            'ids' => ['required', 'array', 'max:500'],
            // Linked products are managed from the products screen.
            'ids.*' => ['integer', Rule::exists('branch_services', 'id')->whereNull('product_id')],
            'action' => ['required', Rule::in(['price', 'commission', 'discount', 'activate', 'deactivate'])],
            'field' => ['required_if:action,price', Rule::in(['min_selling_price', 'max_selling_price', 'price_per_sqm'])],
            'mode' => ['required_if:action,price', Rule::in(['set', 'percent', 'fixed'])],
            'amount' => [
                'required_if:action,price,commission,discount', 'nullable', 'numeric', 'max:9999999',
                ...($isPct ? ['min:0', 'max:100'] : []),
                ...($this->input('mode') === 'set' ? ['min:0'] : []),
            ],
            'preview' => ['boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['amount.required_if' => 'أدخل القيمة.'];
    }
}
