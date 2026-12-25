<?php

namespace App\Http\Requests\BranchService;

use App\Http\Requests\BranchService\Concerns\HandlesNoteExamples;
use App\Http\Requests\BranchService\Concerns\ValidatesSellingPriceBounds;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The "selling settings" of a product linked to a service, from the products screen (client answers
 * — question 4). Only what sync() does not mirror from the product: the employee's two price
 * limits, the maximum discount and note examples — under the services screen's own rules.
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
