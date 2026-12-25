<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

/**
 * Task 187 — a company bank account in a branch; chosen on a "bank transfer from the company
 * account" expense.
 */
class BankAccount extends Model
{
    use SoftDeletes;

    protected $fillable = ['branch_id', 'payment_method_id', 'name', 'bank_name', 'iban_last4'];

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** "Al Rajhi — Main ••1234" as shown in lists and reports. */
    public function label(): string
    {
        return implode(' ', array_filter([
            $this->bank_name ? "{$this->bank_name} — {$this->name}" : $this->name,
            $this->iban_last4 ? "••{$this->iban_last4}" : null,
        ]));
    }

    /**
     * Picker options: the branch's accounts, or all branches for the super admin (null) with the
     * branch name — and the UI filters them by the expense's branch as it filters categories.
     *
     * @return Collection<int, array{id: int, name: string, branchId: int}>
     */
    public static function optionsFor(?int $branchId): Collection
    {
        return self::query()
            ->with('branch:id,name')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('name')
            ->get()
            ->map(fn (self $account) => [
                'id' => $account->id,
                'name' => $branchId === null ? "{$account->label()} — {$account->branch?->name}" : $account->label(),
                'branchId' => $account->branch_id,
            ]);
    }
}
