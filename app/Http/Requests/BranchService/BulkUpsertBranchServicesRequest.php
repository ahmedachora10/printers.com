<?php

namespace App\Http\Requests\BranchService;

use App\Actions\BranchService\BulkUpsertBranchServicesAction;
use App\Models\ServiceTemplate;
use Illuminate\Validation\Rule;

/**
 * The field values follow the single edit's rules; the branches and chosen groups are added to
 * them.
 */
class BulkUpsertBranchServicesRequest extends UpdateBranchServiceRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $template = $this->route('serviceTemplate');

        return [
            ...parent::rules(),
            'branch_ids' => ['required', 'array', 'min:1'],
            // A template owned by a branch (Task 45) is only attached to that branch.
            'branch_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('branches', 'id')->when(
                    $template instanceof ServiceTemplate && $template->branch_id !== null,
                    fn ($rule) => $rule->where('id', $template->branch_id),
                ),
            ],
            'fields' => ['present', 'array'],
            'fields.*' => [Rule::in(array_keys(BulkUpsertBranchServicesAction::GROUPS))],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'branch_ids.required' => 'حدّد فرعاً واحداً على الأقل.',
            'branch_ids.*.exists' => 'أحد الفروع المحدّدة غير متاح لهذه الخدمة.',
        ];
    }
}
