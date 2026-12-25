<?php

namespace App\Http\Requests\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Validator;

/**
 * Task 238 — a create/update request for a ScopedToBranches record. The class defines `protected
 * string $scopedModel`, and the edited record is read from the route parameters.
 *
 * The super admin sends branch_ids[] (empty = general); a request without branch_ids does not
 * change an existing record's scope. Anyone else is pinned to [their branch] whatever they send.
 * Narrowing is refused if the record was used in a branch outside the new scope (nothing is checked
 * on creation).
 */
trait ValidatesBranchScope
{
    protected function prepareForValidation(): void
    {
        $user = $this->user();

        $branchIds = match (true) {
            ! $user?->roleName->isSuperAdmin() => [$user?->branchId],
            $this->has('branch_ids') => (array) $this->input('branch_ids'),
            default => $this->scopedRecord()?->branchIds() ?? [],
        };

        $this->merge(['branch_ids' => array_values(array_unique(array_map('intval', array_filter($branchIds))))]);
    }

    /** @return array<string, mixed> */
    protected function branchScopeRules(): array
    {
        return [
            'branch_ids' => ['array'],
            'branch_ids.*' => ['integer', 'exists:branches,id'],
        ];
    }

    /**
     * The name is unique among everything any branch in the scope can see: no other record of the
     * same name that is general or shares one of its branches (and a general record shares its name
     * with no one).
     */
    protected function uniqueNameInScope(string $message): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($message) {
            $record = $this->scopedRecord();

            $taken = $this->scopedModel::query()
                ->where('name', $value)
                ->when($record, fn ($q) => $q->whereKeyNot($record->getKey()))
                ->visibleToBranch($this->input('branch_ids', []))
                ->exists();

            if ($taken) {
                $fail($message);
            }
        };
    }

    /**
     * Restricting a used record to a scope that leaves out branches using it would leave them on a
     * record they cannot see.
     *
     * @return array<int, callable>
     */
    protected function narrowingCheck(string $usedBy): array
    {
        return [function (Validator $validator) use ($usedBy) {
            $outside = $this->scopedRecord()?->usedOutside($this->input('branch_ids', [])) ?? [];

            if ($outside !== []) {
                $validator->errors()->add('branch_ids', "لها {$usedBy} في: ".implode('، ', $outside).' — أضِفها إلى النطاق أو اتركها عامة.');
            }
        }];
    }

    /** The edited record from the route parameters, or null on creation. */
    private function scopedRecord(): ?Model
    {
        return collect($this->route()?->parameters() ?? [])->first(fn ($p) => $p instanceof $this->scopedModel);
    }
}
