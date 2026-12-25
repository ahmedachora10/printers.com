<?php

namespace App\Models;

use App\Models\Concerns\ScopedToBranches;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

/**
 * Task 146 — a card type (mada, Visa, Mastercard…). Task 243 — "each branch has its own cards": one
 * branch or several, and no branches = general.
 */
class CardType extends Model
{
    use ScopedToBranches, SoftDeletes;

    protected $fillable = ['name'];

    /**
     * The branches of the reconciliations that recorded amounts for this type — so it cannot be
     * restricted to exclude them.
     *
     * @return list<int>
     */
    public function usedInBranchIds(): array
    {
        return DB::table('account_reconciliation_devices')
            ->join('account_reconciliations', 'account_reconciliations.id', '=', 'account_reconciliation_devices.account_reconciliation_id')
            ->where('account_reconciliation_devices.card_type_id', $this->id)
            ->distinct()
            ->pluck('account_reconciliations.branch_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
