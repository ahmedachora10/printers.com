<?php

namespace App\Http\Requests\Expense;

use App\Enums\ExpenseSourceEnum;
use App\Models\ExpenseCategory;
use App\Rules\VisibleToBranch;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Task 187 — what is attached to an expense, shared by recording and editing: the bank account, the
 * attachments, and the linked invoices with their shares.
 */
trait ExpenseLinkRules
{
    /**
     * The account is mandatory for a transfer and has no place in cash — also read by "hand over
     * the delivery amount".
     *
     * @return array<int, mixed>
     */
    public static function bankAccountRule(?int $branchId): array
    {
        $transfer = ExpenseSourceEnum::CompanyTransfer->value;

        return ['nullable', "required_if:paid_from,{$transfer}", "prohibited_unless:paid_from,{$transfer}", 'integer',
            Rule::exists('bank_accounts', 'id')->where('branch_id', $branchId)->whereNull('deleted_at')];
    }

    /**
     * Task 102/238: a category that is general or covers the expense's branch — not another
     * branch's category even if its id is sent. Also read by "hand over the delivery amount".
     *
     * @return array<int, mixed>
     */
    public static function categoryRule(?int $branchId): array
    {
        return ['required', 'integer', new VisibleToBranch(ExpenseCategory::class, $branchId ?? 0)];
    }

    /** @return array<string, mixed> */
    protected function linkRules(?int $branchId): array
    {
        return [
            'bank_account_id' => self::bankAccountRule($branchId),
            'attachments' => ['nullable', 'array', 'max:10'],
            'attachments.*' => ['file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            // Service invoices of the expense's own branch.
            'invoices' => ['nullable', 'array'],
            'invoices.*.id' => ['required', 'integer', 'distinct', Rule::exists('service_invoices', 'id')->where('branch_id', $branchId)->whereNull('deleted_at')],
            'invoices.*.amount' => ['nullable', 'numeric', 'min:0.01'],
        ];
    }

    /**
     * A single invoice takes the whole amount (set by the Action); more than one ⇒ an amount for
     * each, with their sum = the expense total.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            $invoices = $this->input('invoices', []);

            if ($validator->errors()->isNotEmpty() || ! is_array($invoices) || count($invoices) < 2) {
                return;
            }

            $total = bcmul((string) $this->input('qty'), (string) $this->input('unit_price'), 2);
            $split = array_reduce($invoices, fn (string $sum, $link) => bcadd($sum, (string) ($link['amount'] ?? 0), 2), '0');

            if (bccomp($split, $total, 2) !== 0) {
                $validator->errors()->add('invoices', "مجموع المبالغ الموزّعة ({$split}) لا يساوي إجمالي المصروف ({$total}).");
            }
        }];
    }
}
