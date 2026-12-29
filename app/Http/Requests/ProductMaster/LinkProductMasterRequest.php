<?php

namespace App\Http\Requests\ProductMaster;

use App\Http\Requests\Product\StoreProductRequest;
use Illuminate\Validation\Rule;

/**
 * Linking an existing card to branches: one row per branch with its price, cost, minimum and
 * activation. The super admin alone gets here (ProductMasterPolicy::update) and picks the branches.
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
