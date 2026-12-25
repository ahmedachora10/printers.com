<?php

namespace App\Http\Requests\Product;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Task 273: one action on specific branch rows. The category is shared on the card and linking
 * concerns other branches, so both are for the super admin; price, minimum and activation belong to
 * the branch row (ProductPolicy::update on each).
 */
class BulkProductsRequest extends FormRequest
{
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
            'action' => ['required', Rule::in(['category', 'price', 'min_stock', 'branches', 'activate', 'deactivate', 'pos_enable', 'pos_disable'])],
            'category_id' => ['required_if:action,category', 'integer', 'exists:product_categories,id'],
            'field' => ['required_if:action,price', Rule::in(['selling_price', 'cost_price'])],
            'mode' => ['required_if:action,price', Rule::in(['percent', 'fixed'])],
            'amount' => ['required_if:action,price', 'numeric'],
            'min_stock_level' => ['required_if:action,min_stock', 'numeric', 'min:0'],
            'branch_ids' => ['required_if:action,branches', 'array'],
            'branch_ids.*' => ['integer', 'exists:branches,id'],
            // Task 289: optional, as in SellProductAsServiceRequest — empty = each employee's base commission.
            'commission_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'preview' => ['boolean'],
        ];
    }
}
