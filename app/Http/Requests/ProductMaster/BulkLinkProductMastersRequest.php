<?php

namespace App\Http\Requests\ProductMaster;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Linking many cards to branches — the super admin alone (Task 302). */
class BulkLinkProductMastersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()->roleName?->isSuperAdmin();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // "Select all" covers every page, so ids are checked in the action's one query and not
            // by a query for each.
            'ids' => ['required', 'array', 'max:5000'],
            'ids.*' => ['integer'],
            'branch_ids' => ['required', 'array'],
            'branch_ids.*' => ['integer', 'distinct', Rule::exists('branches', 'id')->where('is_active', true)->withoutTrashed()],
            'source_branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'preview' => ['boolean'],
        ];
    }
}
