<?php

namespace App\Actions\ExpenseCategory;

use App\Models\ExpenseCategory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class UpdateExpenseCategoryAction
{
    /** @param array<string, mixed> $data */
    public function handle(ExpenseCategory $expenseCategory, array $data): ExpenseCategory
    {
        DB::transaction(function () use ($expenseCategory, $data) {
            $expenseCategory->update(Arr::except($data, 'branch_ids'));

            // Task 238: [] = general; the status toggle does not send branch_ids, so it leaves them
            // alone.
            if (array_key_exists('branch_ids', $data)) {
                $expenseCategory->branches()->sync($data['branch_ids']);
            }
        });

        return $expenseCategory->fresh();
    }
}
