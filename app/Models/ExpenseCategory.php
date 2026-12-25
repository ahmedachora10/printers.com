<?php

namespace App\Models;

use App\Models\Concerns\ScopedToBranches;
use Database\Factories\ExpenseCategoryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExpenseCategory extends Model
{
    /** @use HasFactory<ExpenseCategoryFactory> */
    use HasFactory;

    /**
     * The branches (Task 238): one branch or several, and no branches = general, seen by every
     * branch.
     */
    use ScopedToBranches;

    protected $fillable = [
        'name',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /** @return HasMany<Expense, $this> */
    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    /** @return list<int> */
    public function usedInBranchIds(): array
    {
        return array_map('intval', $this->expenses()->distinct()->pluck('branch_id')->all());
    }
}
