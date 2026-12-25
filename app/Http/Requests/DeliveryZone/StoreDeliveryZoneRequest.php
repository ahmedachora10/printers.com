<?php

namespace App\Http\Requests\DeliveryZone;

use App\Enums\DeliveryZoneTypeEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDeliveryZoneRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $user = $this->user();

        if (! $user?->roleName->isSuperAdmin()) {
            $this->merge(['branch_id' => $user?->branchId]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $isDistance = $this->input('type') === DeliveryZoneTypeEnum::Distance->value;

        return [
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'type' => ['required', Rule::enum(DeliveryZoneTypeEnum::class)],
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('delivery_zones', 'name')
                    ->whereNull('deleted_at')
                    ->where('branch_id', $this->input('branch_id')),
            ],
            // The lower bound is required for a distance zone only; zero kilometers is a valid
            // value (the first zone starts from the branch itself), so the rule is `min:0`, not
            // `gt:0`.
            'from_km' => [Rule::requiredIf($isDistance), 'nullable', 'numeric', 'min:0', 'max:9999'],
            // Empty = an open-ended "more than so much" zone, which is intended rather than a gap
            // in the form.
            'to_km' => ['nullable', 'numeric', 'gt:from_km', 'max:9999'],
            // The price includes VAT like every price in the system (Task 37), and zero is allowed:
            // free delivery is a promotion that still records the driver's name.
            'price' => ['required', 'numeric', 'min:0', 'max:999999.99'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'is_active' => ['boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'branch_id.required' => 'اختر الفرع.',
            'name.required' => 'اسم الشريحة أو الحي مطلوب.',
            'name.unique' => 'توجد شريحة بهذا الاسم في هذا الفرع بالفعل.',
            'from_km.required' => 'أدخل بداية المسافة بالكيلومتر.',
            'to_km.gt' => 'نهاية المسافة يجب أن تكون أكبر من بدايتها. اتركها فارغة للشريحة المفتوحة.',
            'price.required' => 'أدخل سعر التوصيل.',
            'price.min' => 'السعر لا يقبل قيمة سالبة.',
        ];
    }
}
