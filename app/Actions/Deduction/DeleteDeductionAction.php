<?php

namespace App\Actions\Deduction;

use App\Models\EmployeeDeduction;
use Illuminate\Support\Facades\DB;

/**
 * Client notes: "ability to delete deductions" — a deduction recorded by mistake is undone by
 * deleting it, not by an opposite entry, so the employee does not read two lines about a deduction
 * that never happened.
 *
 * The delete is soft: the row leaves every view and total but stays in the database, and the actor
 * is recorded in the activity log — so an amount that touched an employee's salary keeps its trace.
 */
class DeleteDeductionAction
{
    public function handle(EmployeeDeduction $deduction): void
    {
        DB::transaction(function () use ($deduction) {
            activity('incentives')
                ->performedOn($deduction)
                ->causedBy(auth()->user())
                ->withProperties([
                    'user_id' => $deduction->user_id,
                    'branch_id' => $deduction->branch_id,
                    'amount' => (float) $deduction->amount,
                    'reason' => $deduction->reasonLabel(),
                    'deducted_at' => $deduction->deducted_at?->toDateTimeString(),
                ])
                ->log('حذف حسم موظف');

            $deduction->delete();
        });
    }
}
