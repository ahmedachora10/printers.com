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
            // sometimes: نافذة «فروع المنتج» (تاسك 260) ترسل حقول الفرع وحدها.
            'name' => ['sometimes', 'required', 'string', 'max:255', StoreProductRequest::uniqueMasterName($masterId)],
            // تاسك 237: فئةٌ يراها فرع المنتج (عامة أو تشمله).
            'category_id' => ['sometimes', 'required', 'integer', new VisibleToBranch(ProductCategory::class, $this->route('product')?->branch_id)],
            'unit_id' => ['sometimes', 'required', 'integer', 'exists:product_units,id'],
            // تاسك 51: منتج بالمتر المربع أو الطولي — سعره سعرُ المتر، ونقطة البيع
            // تطلب مقاسه لتشتقّ الكمية التي تُخصم من المخزون.
            'pricing_type' => ['sometimes', Rule::enum(ServicePricingTypeEnum::class)],
            // وحدة شراء واحدة بمعامل: كم وحدةَ مخزون فيها (كرتون = 12 قطعة).
            'purchase_unit_id' => ['nullable', 'integer', 'exists:product_units,id'],
            'purchase_unit_factor' => ['nullable', 'required_with:purchase_unit_id', 'numeric', 'gt:0', 'max:99999'],
            'cost_price' => ['required', 'numeric', 'min:0'],
            'selling_price' => ['required', 'numeric', 'min:0'],
            // تاسك 241: شرائح السعر حسب الكمية.
            ...$this->priceTierRules(),
            'min_stock_level' => ['nullable', 'numeric', 'min:0'],
            'barcode' => ['nullable', 'string', 'max:100', Rule::unique('product_masters', 'barcode')->ignore($masterId)->withoutTrashed()],
            'is_active' => ['boolean'],
        ];

        // البيانات الأساسية مشتركةٌ بين الفروع ويعدّلها مدير النظام وحده؛ ما يرسله
        // غيره منها يُسقط، ويبقى له سعر فرعه وحدّه الأدنى وتفعيله وتكلفته.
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
