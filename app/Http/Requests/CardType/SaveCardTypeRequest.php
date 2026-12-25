<?php

namespace App\Http\Requests\CardType;

use App\Http\Requests\Concerns\ValidatesBranchScope;
use App\Models\CardType;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Task 146/243 — add/edit a card type. A branch manager for their own branch only; the super admin
 * picks one branch, several, or none (general). Narrowing is refused if a reconciliation of a
 * branch outside the scope recorded amounts for the type.
 */
class SaveCardTypeRequest extends FormRequest
{
    use ValidatesBranchScope;

    protected string $scopedModel = CardType::class;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...$this->branchScopeRules(),
            'name' => ['required', 'string', 'max:100', $this->uniqueNameInScope('يوجد نوع بطاقة بهذا الاسم.')],
        ];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return $this->narrowingCheck('مطابقات');
    }
}
