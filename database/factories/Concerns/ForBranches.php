<?php

namespace Database\Factories\Concerns;

use Illuminate\Database\Eloquent\Model;

/**
 * Task 238 — a factory for a ScopedToBranches model: its scope is these branches; without calling
 * it = general.
 */
trait ForBranches
{
    public function forBranches(int ...$branchIds): static
    {
        return $this->afterCreating(fn (Model $model) => $model->branches()->sync($branchIds));
    }
}
