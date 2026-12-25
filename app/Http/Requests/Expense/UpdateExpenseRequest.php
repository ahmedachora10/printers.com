<?php

namespace App\Http\Requests\Expense;

use App\Enums\ExpenseSourceEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateExpenseRequest extends FormRequest
{
    use ExpenseLinkRules;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $expense = $this->route('expense');
        $branchId = $expense->branch_id;

        return [
            // Task 198: a settlement's driver can be changed but not cleared (so the expense stays
            // a settlement), and is not added to an ordinary expense.
            'delivery_provider_id' => $expense->delivery_provider_id === null ? ['prohibited'] : ['required', 'integer',
                Rule::exists('delivery_providers', 'id')->where('branch_id', $branchId)
                    ->where(fn ($q) => $q->where('is_active', true)->orWhere('id', $expense->delivery_provider_id))],
            'expense_category_id' => self::categoryRule($branchId),
            'qty' => ['required', 'numeric', 'min:0.01'],
            'unit_price' => ['required', 'numeric', 'min:0'],
            // Task 110: mandatory — only cash is subtracted from "remaining cash".
            'paid_from' => ['required', Rule::enum(ExpenseSourceEnum::class)],
            'supplier_name' => ['nullable', 'string', 'max:255'],
            'receipt_reference' => ['nullable', 'string', 'max:255'],
            'comment' => ['nullable', 'string', 'max:1000'],
            ...$this->linkRules($branchId),
            // Task 187: existing attachments the user removes in the dialog.
            'remove_attachment_ids' => ['nullable', 'array'],
            'remove_attachment_ids.*' => ['integer'],
            // Task 135: the accountant does not move an expense to a past date — its current date
            // remains acceptable.
            'date' => ['required', 'date', Rule::when(
                ! StoreExpenseRequest::canBackdate() && $this->input('date') !== $this->route('expense')->date?->toDateString(),
                ['after_or_equal:today'],
            )],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['date.after_or_equal' => 'تسجيل مصروف بتاريخ قديم متاح لمدير الفرع ومدير النظام فقط.'];
    }
}
