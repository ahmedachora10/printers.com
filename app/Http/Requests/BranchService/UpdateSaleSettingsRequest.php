<?php

namespace App\Http\Requests\BranchService;

use App\Http\Requests\BranchService\Concerns\HandlesNoteExamples;
use App\Http\Requests\BranchService\Concerns\ValidatesSellingPriceBounds;
use Illuminate\Foundation\Http\FormRequest;

/**
 * «إعدادات البيع» للمنتج المربوط بخدمة، من شاشة المنتجات (أجوبة العميل —
 * السؤال 4). ما لا يعكسه sync() من المنتج فقط: حدّا سعر البيع للموظف، أقصى
 * خصم، وأمثلة الملاحظات — بقواعد شاشة الخدمات نفسها.
 */
class UpdateSaleSettingsRequest extends FormRequest
{
    use HandlesNoteExamples;
    use ValidatesSellingPriceBounds;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeNoteExamples();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...$this->noteExampleRules(),
            'max_discount_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'max_selling_price' => ['nullable', 'numeric', 'min:0'],
            'min_selling_price' => ['nullable', 'numeric', 'min:0', ...$this->sellingPriceFloorRules()],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [...$this->noteExampleMessages(), ...$this->sellingPriceBoundMessages()];
    }
}
