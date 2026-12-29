<?php

namespace App\Http\Requests\User;

use App\Enums\ProductPermissionEnum;
use App\Enums\Roles;
use App\Rules\SingleBranchManager;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Rules\RequiredIf;

class StoreUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'username' => [
                'required', 'string', 'max:255', 'regex:/^[a-zA-Z0-9._-]+$/',
                Rule::unique('users', 'username'),
            ],
            'email' => [
                'required', 'email', 'max:255',
                Rule::unique('users', 'email'),
            ],
            'phone' => ['nullable', 'string', 'max:20'],
            'password' => ['required', 'confirmed', Password::defaults()],
            'role' => ['required', Rule::in($this->assignableRoles())],
            // An agent on top of their role: appears in agent lists, with terms set from the agents
            // page.
            'is_agent' => ['sometimes', 'boolean'],
            'branch_id' => [$this->branchRequired(), 'nullable', 'integer', 'exists:branches,id', new SingleBranchManager($this->input('role'))],
            ...$this->permissionRules(),
            'salary' => ['nullable', 'numeric', 'min:0'],
            'base_commission_pct' => ['nullable', 'numeric', 'between:0,100'],
            'referral_commission_pct' => ['nullable', 'numeric', 'between:0,100'],
            'joined_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:20000'],
            'is_active' => ['boolean'],
        ];
    }

    /** The auditor and the products manager work in one branch, so the super admin must name it. */
    protected function branchRequired(): RequiredIf
    {
        return Rule::requiredIf(fn () => in_array($this->input('role'), [Roles::AUDITOR->value, Roles::PRODUCTS_MANAGER->value], true)
            && $this->user()->roleName->isSuperAdmin());
    }

    /**
     * Task 312: a products manager's permissions are set by the super admin alone; from anyone else
     * they are dropped and the user keeps theirs.
     *
     * @return array<string, mixed>
     */
    protected function permissionRules(): array
    {
        return $this->user()->roleName->isSuperAdmin() && $this->input('role') === Roles::PRODUCTS_MANAGER->value
            ? ['permissions' => ['sometimes', 'array'], 'permissions.*' => ['distinct', Rule::enum(ProductPermissionEnum::class)]]
            : ['permissions' => ['exclude']];
    }

    /**
     * Roles the current actor is allowed to assign.
     *
     * @return list<string>
     */
    protected function assignableRoles(): array
    {
        return $this->user()->roleName->isSuperAdmin()
            ? Roles::all()
            : [Roles::AUDITOR->value, Roles::ACCOUNTANT->value, Roles::PRODUCTS_MANAGER->value, Roles::EMPLOYEE->value, Roles::AGENT->value];
    }
}
