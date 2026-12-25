<?php

namespace App\Http\Requests\ProductCategory;

use App\Http\Requests\Concerns\ValidatesBranchScope;
use App\Models\ProductCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Creating and editing a product category (Task 237) — the expense categories rule: a branch
 * manager for their branch alone; the super admin for one branch, several, or general. Narrowing is
 * refused if the category has products outside the scope.
 */
class StoreProductCategoryRequest extends FormRequest
{
    use ValidatesBranchScope;

    protected string $scopedModel = ProductCategory::class;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...$this->branchScopeRules(),
            'name' => ['required', 'string', 'max:255', $this->uniqueNameInScope('يوجد فئة منتج بهذا الاسم متاحة لهذا الفرع بالفعل.')],
            'is_active' => ['boolean'],
            // Task 262(b): "active / stopped" per branch — super admin only.
            'stopped_branch_ids' => [Rule::excludeIf(! $this->user()->roleName->isSuperAdmin()), 'array'],
            'stopped_branch_ids.*' => ['integer', 'exists:branches,id'],
        ];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return $this->narrowingCheck('منتجات');
    }
}
