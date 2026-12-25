<?php

namespace App\Actions\BankAccount;

use App\Models\BankAccount;

/** Task 187 — save a branch's bank account. */
class SaveBankAccountAction
{
    /** @param array{branch_id: int, name: string, bank_name?: ?string, iban_last4?: ?string, payment_method_id?: ?int} $data */
    public function handle(array $data, ?BankAccount $account = null): BankAccount
    {
        $account ??= new BankAccount;
        $account->fill($data)->save();

        return $account;
    }
}
