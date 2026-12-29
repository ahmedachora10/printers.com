<?php

namespace App\Http\Requests\Product;

use App\Enums\ServicePricingTypeEnum;
use App\Http\Requests\Concerns\ValidatesPriceTiers;
use App\Models\ProductCategory;
use App\Models\ProductMaster;
use App\Rules\VisibleToBranch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateProductRequest extends FormRequest
{
    use ValidatesPriceTiers;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $masterId = $this->route('product')?->product_master_id;

        $rules = [
            'sku' => ['nullable', 'string', 'max:100', Rule::unique('product_masters', 'sku')->ignore($masterId)->withoutTrashed()],
            // sometimes: the "product branches" dialog (Task 260) sends the branch fields alone.
            'name' => ['sometimes', 'required', 'string', 'max:255', StoreProductRequest::uniqueMasterName($masterId)],
            // Task 237: a category the product's branch can see (general or covering it).
            'category_id' => ['sometimes', 'required', 'integer', new VisibleToBranch(ProductCategory::class, $this->route('product')?->branch_id)],
            'unit_id' => ['sometimes', 'required', 'integer', 'exists:product_units,id'],
            // Task 51: a square- or linear-meter product — its price is per meter, and the POS asks
            // for its dimensions to derive the quantity deducted from stock.
            'pricing_type' => ['sometimes', Rule::enum(ServicePricingTypeEnum::class)],
            // One purchase unit with a factor: how many stock units it holds (carton = 12 pieces).
            'purchase_unit_id' => ['nullable', 'integer', 'exists:product_units,id'],
            'purchase_unit_factor' => ['nullable', 'required_with:purchase_unit_id', 'numeric', 'gt:0', 'max:99999'],
            'cost_price' => $this->user()->seesProductCosts() ? ['required', 'numeric', 'min:0'] : ['exclude'],
            'selling_price' => ['required', 'numeric', 'min:0'],
            // Task 241: price tiers by quantity.
            ...$this->priceTierRules(),
            'min_stock_level' => ['nullable', 'numeric', 'min:0'],
            'barcode' => ['nullable', 'string', 'max:100', Rule::unique('product_masters', 'barcode')->ignore($masterId)->withoutTrashed()],
            'is_active' => ['boolean'],
        ];

        // The basic data is shared between branches and edited by the super admin alone; whatever
        // others send of it is dropped, leaving them their branch's price, minimum, activation and
        // cost.
        if (! $this->user()->roleName?->isSuperAdmin()) {
            foreach (ProductMaster::SHARED as $field) {
                $rules[$field] = ['exclude'];
            }
        }

        return $rules;
    }

    protected function prepareForValidation(): void
    {
        $this->normalizePriceTiers();
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [fn (Validator $v) => $this->priceTierCheck($v)];
    }
}
