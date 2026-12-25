<?php

namespace App\Http\Requests\BranchService;

use App\Enums\LineAgentCommissionTypeEnum;
use App\Http\Requests\BranchService\Concerns\ValidatesAgentCommissionTerms;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Task 153 — the type and value of each agent's commission on a branch service; a null type = no
 * setting.
 */
class UpdateAgentCommissionsRequest extends FormRequest
{
    use ValidatesAgentCommissionTerms;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $branchId = $this->route('branchService')->branch_id;

        return [
            'commissions' => ['present', 'array'],
            'commissions.*.agent_id' => [
                'required',
                // The branch link is in agent_branch, not users.branch_id (Task 20-d).
                Rule::exists('agent_branch', 'agent_id')->where('branch_id', $branchId),
            ],
            'commissions.*.commission_type' => ['nullable', Rule::enum(LineAgentCommissionTypeEnum::class)],
            'commissions.*.commission_value' => ['required_with:commissions.*.commission_type', 'nullable', 'numeric', 'min:0'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $measured = $this->route('branchService')->pricing_type?->isMeasured() === true;
            $this->validateAgentTerms($validator, fn () => $measured);
        }];
    }
}
