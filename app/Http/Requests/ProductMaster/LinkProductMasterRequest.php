<?php

namespace App\Http\Requests\ProductMaster;

use App\Http\Requests\Product\StoreProductRequest;
use Illuminate\Validation\Rule;

/**
 * ربط بطاقة قائمة بفروع: صفٌّ لكل فرع بسعره وتكلفته وحدّه الأدنى وتفعيله.
 * الفروع كما في إنشاء المنتج ({@see StoreProductRequest::branchIds()}): مدير
 * النظام يختار، ومدير الفرع مثبَّتٌ على فرعه.
 */
class LinkProductMasterRequest extends StoreProductRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'branch_ids' => [Rule::requiredIf((bool) $this->user()->roleName?->isSuperAdmin()), 'array'],
            'branch_ids.*' => ['integer', 'distinct', 'exists:branches,id'],
            'cost_price' => ['required', 'numeric', 'min:0'],
            'selling_price' => ['required', 'numeric', 'min:0'],
            ...$this->priceTierRules(),
            'min_stock_level' => ['nullable', 'numeric', 'min:0'],
            'is_active' => ['boolean'],
        ];
    }
}
