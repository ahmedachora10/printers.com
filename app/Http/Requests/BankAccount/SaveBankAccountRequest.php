<?php

namespace App\Http\Requests\BankAccount;

use App\Models\PaymentMethod;
use App\Rules\VisibleToBranch;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Task 187 — add/edit a bank account. Anyone but the super admin is pinned to their branch whatever
 * they send.
 */
class SaveBankAccountRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $user = $this->user();

        if (! $user->roleName->isSuperAdmin()) {
            $this->merge(['branch_id' => $user->branchId]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'name' => ['required', 'string', 'max:100'],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'iban_last4' => ['nullable', 'digits:4'],
            // Task 234: the matching payment method in the sales report — general or of the
            // account's own branch.
            'payment_method_id' => ['nullable', 'integer', new VisibleToBranch(PaymentMethod::class, $this->integer('branch_id'))],
        ];
    }
}
