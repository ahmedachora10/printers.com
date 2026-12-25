<?php

namespace App\Http\Requests\Shipping;

use App\Enums\ExpenseSourceEnum;
use App\Http\Requests\Expense\StoreExpenseRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SettleDeliveryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The accountant does not change the amount — the delivery's wage is handed over as is, and the
     * manager settles a free one.
     */
    protected function prepareForValidation(): void
    {
        if ($this->user()->roleName->isAccountant()) {
            $this->merge(['amount' => $this->route('shipment')->fee]);
        }
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return $this->user()->roleName->isAccountant()
            ? ['amount.gt' => 'لا يحدّد المحاسب مبلغ توصيلٍ مجاني — يسوّيه مدير الفرع']
            : [];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        // Task 170: settlement is of a delivery, and its branch is its invoice's.
        $branchId = $this->route('shipment')->invoice?->branch_id;

        return [
            'amount' => ['required', 'numeric', 'gt:0'],
            'paid_from' => ['required', Rule::enum(ExpenseSourceEnum::class)],
            // Task 187: a transfer from the branch's bank account.
            'bank_account_id' => StoreExpenseRequest::bankAccountRule($branchId),
            'expense_category_id' => StoreExpenseRequest::categoryRule($branchId),
        ];
    }
}
