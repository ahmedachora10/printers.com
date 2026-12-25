<?php

namespace App\Http\Requests\BranchService;

use App\Enums\ServicePricingTypeEnum;
use App\Http\Requests\BranchService\Concerns\HandlesNoteExamples;
use App\Http\Requests\BranchService\Concerns\ValidatesSellingPriceBounds;
use App\Http\Requests\Concerns\ValidatesPriceTiers;
use App\Models\BranchService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateBranchServiceRequest extends FormRequest
{
    use HandlesNoteExamples;
    use ValidatesPriceTiers;
    use ValidatesSellingPriceBounds;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeNoteExamples();
        $this->normalizePriceTiers();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...$this->noteExampleRules(),
            // Task 241: price tiers by quantity.
            ...$this->priceTierRules(),
            'base_commission_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'max_discount_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            // The selling price cap and floor (both optional): empty = open on that side. Their
            // meaning follows the pricing type — the unit price for a per-piece service and the
            // meter price for a square-meter one.
            'max_selling_price' => ['nullable', 'numeric', 'min:0'],
            'min_selling_price' => ['nullable', 'numeric', 'min:0', ...$this->sellingPriceFloorRules()],
            'pricing_type' => ['nullable', Rule::enum(ServicePricingTypeEnum::class)],
            // Task 80: `price_per_sqm` reads as "unit price" — the square meter price for square
            // and the linear meter price for linear, so it is required for both.
            'price_per_sqm' => ['nullable', 'required_if:pricing_type,sqm', 'required_if:pricing_type,linear', 'numeric', 'min:0'],
            'agent_commission_per_sqm' => ['nullable', 'numeric', 'min:0'],
            // Materials: a switch + a default cost per unit filled in the POS. Zero is accepted —
            // it means "it has materials but the amount is entered with each invoice".
            'has_materials' => ['boolean'],
            'materials_cost' => ['nullable', 'numeric', 'min:0'],
            'is_active' => ['boolean'],
        ];
    }

    /**
     * Task 116 — a branch manager does not enable a service the super admin disabled: disabling
     * from above is final, and an activation that is stored but does not sell is a lie on the
     * screen.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            // The parameter name in the resource route is `branch_service`.
            $service = $this->route('branch_service');

            if (! $this->boolean('is_active') || ! $service instanceof BranchService) {
                return;
            }

            if ($service->serviceTemplate?->is_active === false) {
                $validator->errors()->add('is_active', 'الخدمة معطَّلة من الإدارة على مستوى النظام، فلا تُفعَّل في الفرع.');
            }
        });
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [fn (Validator $v) => $this->priceTierCheck($v, $this->float('min_selling_price'), $this->float('max_selling_price'))];
    }

    public function messages(): array
    {
        return [
            ...$this->noteExampleMessages(),
            ...$this->sellingPriceBoundMessages(),
            'price_per_sqm.required_if' => 'أدخل سعر وحدة القياس للخدمات المسعّرة بالمتر المربع أو الطولي.',
        ];
    }
}
