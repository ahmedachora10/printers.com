<?php

namespace App\Http\Requests\Concerns;

use Illuminate\Validation\Rule;

/** Task 309 — the linked branches, in the create and edit branch requests. */
trait ValidatesBranchLinks
{
    /**
     * The form is multipart (the logo), where an empty array is not sent at all, so the ids arrive
     * as "3,7" and an empty field means "independent".
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('linked_branch_ids')) {
            $this->merge(['linked_branch_ids' => array_filter(explode(',', (string) $this->input('linked_branch_ids')))]);
        }
    }

    /** @return array<string, mixed> */
    protected function branchLinkRules(): array
    {
        return [
            'linked_branch_ids' => ['sometimes', 'array'],
            'linked_branch_ids.*' => ['integer', 'distinct', Rule::exists('branches', 'id')->withoutTrashed(), Rule::notIn([$this->route('branch')?->id])],
        ];
    }
}
