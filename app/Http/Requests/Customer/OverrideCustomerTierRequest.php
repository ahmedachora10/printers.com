<?php

namespace App\Http\Requests\Customer;

use App\Enums\CustomerTierEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OverrideCustomerTierRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // The tier is per branch: the super admin picks the branch when the customer is in more
            // than one.
            'branch_id' => ['nullable', 'integer'],
            'tier' => ['required', Rule::enum(CustomerTierEnum::class)],
            // An optional cumulative spend correction accompanying the demotion: leaving it empty
            // keeps it as is, so the engine promotes the customer again at the first paid invoice.
            'cumulative_spend' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'tier.required' => 'اختر المستوى.',
            'reason.required' => 'سبب التعديل مطلوب — يُحفظ في سجلّ العميل.',
            'cumulative_spend.numeric' => 'الإنفاق التراكمي يجب أن يكون رقماً.',
        ];
    }
}
