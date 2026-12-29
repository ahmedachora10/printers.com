<?php

namespace App\Actions\User;

use App\Actions\Branch\UpdateBranchAction;
use App\Enums\Roles;
use App\Models\Branch;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class CreateUserAction
{
    public function __construct(
        private UpdateBranchAction $updateBranchAction
    ) {}

    /** @param array<string, mixed> $data */
    public function handle(array $data): User
    {
        $actor = Auth::user();

        // Branch-scoped actors can only create users inside their own branch.
        if (! $actor->roleName->isSuperAdmin()) {
            $data['branch_id'] = $actor->branchId;
        }

        return DB::transaction(function () use ($data) {
            $role = Arr::pull($data, 'role');
            $isAgent = (bool) Arr::pull($data, 'is_agent', false);
            $salary = Arr::pull($data, 'salary');
            $permissions = Arr::pull($data, 'permissions');

            // Password is hashed via the model's 'hashed' cast.
            $user = User::create($data);

            // Task 257: a new employee's salary takes effect from their hiring month, otherwise
            // from this month.
            if ((float) $salary > 0) {
                $user->setSalary($salary, $user->joined_date ?? CarbonImmutable::now());
            }

            if ($role) {
                $user->addRoles(array_unique([$role, ...($isAgent ? [Roles::AGENT->value] : [])]));
            }

            // Task 312: sent for a products manager alone, by the super admin alone.
            $permissions !== null && $user->syncPermissions($permissions);

            $isAgent && $user->ensureAgentBranch();

            if ($role === Roles::BRANCH_ADMIN->value && ! empty($data['branch_id'])) {
                $this->updateBranchAction->handle(Branch::find($data['branch_id']), ['owner_id' => $user->id]);
            }

            return $user;
        });
    }
}
