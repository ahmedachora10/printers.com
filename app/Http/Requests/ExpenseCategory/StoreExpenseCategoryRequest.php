<?php

namespace App\Http\Requests\ExpenseCategory;

use App\Http\Requests\Concerns\ValidatesBranchScope;
use App\Models\ExpenseCategory;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Creating and editing an expense category (Tasks 102/231/238): a branch manager writes for their
 * branch alone; the super admin picks one branch, several, or none, making it general. Narrowing is
 * refused if the category has expenses in a branch outside the new scope.
 */
class StoreExpenseCategoryRequest extends FormRequest
{
    use ValidatesBranchScope;

    protected string $scopedModel = ExpenseCategory::class;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...$this->branchScopeRules(),
            // Unique among what any branch in the scope sees. Two separate branches may both name
            // one "Electricity".
            'name' => ['required', 'string', 'max:255', $this->uniqueNameInScope('يوجد فئة مصروف بهذا الاسم متاحة لهذا الفرع بالفعل.')],
            'is_active' => ['boolean'],
        ];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return $this->narrowingCheck('مصروفات');
    }
}
