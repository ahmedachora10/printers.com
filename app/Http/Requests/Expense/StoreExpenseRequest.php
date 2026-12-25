<?php

namespace App\Http\Requests\Expense;

use App\Enums\ExpenseSourceEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class StoreExpenseRequest extends FormRequest
{
    use ExpenseLinkRules;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $user = Auth::user();

        // Non super-admins always book expenses against their own branch;
        // only super-admin chooses the branch from the form.
        if (! $user->roleName?->isSuperAdmin()) {
            $this->merge(['branch_id' => $user->branchId]);
        }
    }

    public static function canBackdate(): bool
    {
        $role = Auth::user()->roleName;

        return (bool) ($role?->isSuperAdmin() || $role?->isBranchAdmin());
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            // Task 259: an employee request has no category — the accountant picks it on
            // acceptance.
            'expense_category_id' => $this->routeIs('expenses.request') ? ['exclude'] : self::categoryRule($this->integer('branch_id')),
            'qty' => ['required', 'numeric', 'min:0.01'],
            'unit_price' => ['required', 'numeric', 'min:0'],
            // Task 110: mandatory — only cash is subtracted from "remaining cash".
            'paid_from' => ['required', Rule::enum(ExpenseSourceEnum::class)],
            'supplier_name' => ['nullable', 'string', 'max:255'],
            'receipt_reference' => ['nullable', 'string', 'max:255'],
            'comment' => ['nullable', 'string', 'max:1000'],
            ...$this->linkRules($this->integer('branch_id')),
            // Task 135: a past date is for the branch manager and super admin only.
            'date' => ['required', 'date', Rule::when(! self::canBackdate(), ['after_or_equal:today'])],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['date.after_or_equal' => 'تسجيل مصروف بتاريخ قديم متاح لمدير الفرع ومدير النظام فقط.'];
    }
}
