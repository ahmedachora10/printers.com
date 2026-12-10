<?php

namespace App\Http\Requests\ProductMaster;

use App\Enums\ServicePricingTypeEnum;
use App\Http\Requests\Product\StoreProductRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** البيانات الأساسية المشتركة بين الفروع — مدير النظام وحده (ProductMasterPolicy::update). */
class UpdateProductMasterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $master = $this->route('productMaster');

        return [
            // اسم المتغيّر يُشتقّ من أبيه ولونه ومقاسه، فلا يُرسل.
            'name' => [Rule::requiredIf($master->variant_of_id === null), 'string', 'max:255', StoreProductRequest::uniqueMasterName($master->id)],
            'sku' => ['required', 'string', 'max:100', Rule::unique('product_masters', 'sku')->ignore($master->id)->withoutTrashed()],
            'barcode' => ['nullable', 'string', 'max:100', Rule::unique('product_masters', 'barcode')->ignore($master->id)->withoutTrashed()],
            'category_id' => ['required', 'integer', 'exists:product_categories,id'],
            'unit_id' => ['required', 'integer', 'exists:product_units,id'],
            'pricing_type' => ['required', Rule::enum(ServicePricingTypeEnum::class)],
            'purchase_unit_id' => ['nullable', 'integer', 'exists:product_units,id'],
            'purchase_unit_factor' => ['nullable', 'required_with:purchase_unit_id', 'numeric', 'gt:0', 'max:99999'],
            'description' => ['nullable', 'string', 'max:5000'],
            'color' => ['nullable', 'string', 'max:50'],
            'size' => ['nullable', 'string', 'max:50'],
        ];
    }
}
