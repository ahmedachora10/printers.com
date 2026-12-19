<?php

namespace App\Http\Requests\Product;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * تاسك 273: إجراءٌ واحد على صفوف فروعٍ محدّدة. الفئة مشتركة على البطاقة والربط بفروعٍ أخرى،
 * فكلاهما لمدير النظام؛ والسعر والحدّ والتفعيل لصفّ الفرع (ProductPolicy::update لكل صفّ).
 */
class BulkProductsRequest extends FormRequest
{
    public const ACTIONS = ['category', 'price', 'min_stock', 'branches', 'activate', 'deactivate'];

    public function authorize(): bool
    {
        return ! in_array($this->input('action'), ['category', 'branches'], true) || (bool) $this->user()->roleName?->isSuperAdmin();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'max:500'],
            'ids.*' => ['integer', 'exists:products,id'],
            'action' => ['required', Rule::in(self::ACTIONS)],
            'category_id' => ['required_if:action,category', 'integer', 'exists:product_categories,id'],
            'field' => ['required_if:action,price', Rule::in(['selling_price', 'cost_price'])],
            'mode' => ['required_if:action,price', Rule::in(['percent', 'fixed'])],
            'amount' => ['required_if:action,price', 'numeric'],
            'min_stock_level' => ['required_if:action,min_stock', 'numeric', 'min:0'],
            'branch_ids' => ['required_if:action,branches', 'array'],
            'branch_ids.*' => ['integer', 'exists:branches,id'],
            'preview' => ['boolean'],
        ];
    }
}
