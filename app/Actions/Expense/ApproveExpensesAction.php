<?php

namespace App\Actions\Expense;

use App\Models\Expense;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Task 113 — approves whatever is unapproved in the given query: a single expense or everything
 * matching the screen's filters. One update without model events, so instead of a log row per
 * expense there is one row for the operation.
 */
class ApproveExpensesAction
{
    /** @param Builder<Expense> $query */
    public function handle(Builder $query): int
    {
        return DB::transaction(function () use ($query) {
            // Task 157: an employee request is accepted first — what is not counted yet cannot be
            // approved.
            $pending = (clone $query)->whereNull('approved_at')->where(Expense::counted());
            $count = (clone $pending)->count();
            $total = (float) (clone $pending)->sum('total');

            if ($count === 0) {
                return 0;
            }

            $pending->toBase()->update(['approved_at' => now(), 'approved_by' => auth()->id(), 'updated_at' => now()]);

            activity('expenses')
                ->causedBy(auth()->user())
                ->withProperties(['count' => $count, 'total' => $total])
                ->log("اعتماد {$count} مصروف بمجموع ".number_format($total, 2).' ر.س');

            return $count;
        });
    }
}
