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

class UpdateUserAction
{
    public function __construct(
        private UpdateBranchAction $updateBranchAction
    ) {}

    /** @param array<string, mixed> $data */
    public function handle(User $user, array $data): User
    {
        $actor = Auth::user();

        $role = Arr::pull($data, 'role');
        // Absent (e.g. the status toggle) = keep whatever agent role they hold.
        $isAgent = (bool) Arr::pull($data, 'is_agent', $user->isAgent());

        // Branch-scoped actors keep managed users inside their own branch.
        if (! $actor->roleName->isSuperAdmin() && array_key_exists('branch_id', $data)) {
            $data['branch_id'] = $actor->branchId;
        }

        // Task 257: salary is a record with an effective month — not a column to overwrite.
        $salary = Arr::pull($data, 'salary');
        $permissions = Arr::pull($data, 'permissions');
        $salaryFrom = Arr::pull($data, 'salary_from');

        // Leave the password untouched when not provided.
        if (array_key_exists('password', $data) && empty($data['password'])) {
            unset($data['password']);
        }

        return DB::transaction(function () use ($user, $data, $role, $isAgent, $salary, $salaryFrom, $permissions) {
            $user->update($data);

            if ($salary !== null) {
                $from = $salaryFrom ? CarbonImmutable::createFromFormat('!Y-m', $salaryFrom) : CarbonImmutable::now();
                $user->setSalary($salary, $from);
            }

            if ($role) {
                $user->syncRoles(array_unique([$role, ...($isAgent ? [Roles::AGENT->value] : [])]));
            }

            // Task 312: sent for a products manager alone, by the super admin alone.
            $permissions !== null && $user->syncPermissions($permissions);

            $isAgent && $user->ensureAgentBranch();

            if ($role === Roles::BRANCH_ADMIN->value && ! empty($data['branch_id'])) {
                // Release any other branch this user currently manages so a
                // manager only ever owns a single branch.
                Branch::query()
                    ->where('owner_id', $user->id)
                    ->where('id', '!=', $data['branch_id'])
                    ->update(['owner_id' => null]);

                $this->updateBranchAction->handle(Branch::find($data['branch_id']), ['owner_id' => $user->id]);
            }

            return $user->refresh();
        });
    }
}
