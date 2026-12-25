<?php

namespace App\Models\Concerns;

use App\Models\Branch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;

/**
 * Task 238 — data whose branches the super admin sets: one branch or several, and no branches =
 * general for every branch. A branch manager owns what is scoped to their branch alone.
 *
 * Used by: expense categories, product categories (237), payment methods (242), card types (243).
 * The pivot table follows Laravel's default name: branch_{model}.
 *
 * Each model defines usedInBranchIds(): the branches that used it — so it cannot be restricted to
 * exclude them.
 */
trait ScopedToBranches
{
    /** @return BelongsToMany<Branch, $this> */
    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class);
    }

    /**
     * The general ones + those covering the branch (or any branch in the list — requests measure
     * name clashes with it). null or [] = everything unrestricted (the super admin, or a general
     * scope that clashes with every record).
     *
     * @param  Builder<$this>  $query
     * @param  int|list<int>|null  $branchIds
     */
    public function scopeVisibleToBranch(Builder $query, int|array|null $branchIds): void
    {
        if ($branchIds === null || $branchIds === []) {
            return;
        }

        $query->where(fn (Builder $q) => $q
            ->whereDoesntHave('branches')
            ->orWhereHas('branches', fn (Builder $b) => $b->whereKey($branchIds)));
    }

    /**
     * The active general ones + everything scoped to the branch alone (active or disabled) — the
     * branch manager's management screen (Task 240).
     *
     * @param  Builder<$this>  $query
     */
    public function scopeManagedListFor(Builder $query, int $branchId): void
    {
        $query->visibleToBranch($branchId)
            ->where(fn (Builder $q) => $q->where('is_active', true)
                ->orWhere(fn (Builder $own) => $own
                    ->whereHas('branches', fn (Builder $b) => $b->whereKey($branchId))
                    ->whereDoesntHave('branches', fn (Builder $b) => $b->whereKeyNot($branchId))));
    }

    /**
     * The "scope" filter on the super admin's screens: "global" = the general ones alone, and a
     * number = those covering that branch.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeInBranchFilter(Builder $query, ?string $filter): void
    {
        $query->when(filled($filter), fn (Builder $q) => $filter === 'global'
            ? $q->whereDoesntHave('branches')
            : $q->whereHas('branches', fn (Builder $b) => $b->whereKey((int) $filter)));
    }

    /** Its scope is this branch alone — so that branch's manager owns it. */
    public function isOwnedBy(?int $branchId): bool
    {
        return $branchId !== null && $this->branchIds() === [$branchId];
    }

    /**
     * Options for the active lists: expense categories and their report, and product categories
     * (Task 262). When the user sees all branches (`$branchId === null`) the category's branch
     * names are appended to it, so two branches' "electricity" are not confused, and the dialog
     * filters by the chosen branch through branchIds (empty = general).
     *
     * @return Collection<int, array{id: int, name: string, branchIds: list<int>}>
     */
    public static function activeOptionsFor(?int $branchId): Collection
    {
        return static::query()
            ->with('branches:id,name')
            ->visibleToBranch($branchId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(fn (self $category) => [
                'id' => $category->id,
                'name' => $branchId === null && $category->branches->isNotEmpty()
                    ? "{$category->name} — {$category->branches->pluck('name')->join('، ')}"
                    : $category->name,
                'branchIds' => $category->branchIds(),
            ]);
    }

    /** @return list<int> */
    public function branchIds(): array
    {
        return array_map('intval', $this->branches->modelKeys());
    }

    /**
     * The names of the branches that used it and fall outside $branchIds — empty if the scope is
     * general.
     *
     * @param  list<int>  $branchIds
     * @return list<string>
     */
    public function usedOutside(array $branchIds): array
    {
        if ($branchIds === []) {
            return [];
        }

        $missing = array_diff($this->usedInBranchIds(), $branchIds);

        return $missing === [] ? [] : Branch::query()->whereKey($missing)->orderBy('name')->pluck('name')->all();
    }

    /** @return list<int> */
    abstract public function usedInBranchIds(): array;
}
