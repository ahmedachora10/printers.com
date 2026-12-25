<?php

namespace App\Actions\BranchService;

use App\Enums\Roles;
use App\Models\Agent;
use App\Models\AgentService;
use App\Models\Branch;
use App\Models\User;
use App\Models\UserService;
use Illuminate\Support\Collection;

/**
 * What the "employee commissions" and "agent commissions" dialogs need for a page of services: each
 * branch's employees and agents, and the rates set for each service. Read by the branch services
 * screen, the service templates screen and the products screen (for a product linked to a service)
 * — a single source.
 */
class BuildServiceCommissionEditorsAction
{
    /**
     * @param  iterable<int>  $branchIds
     * @param  iterable<int>  $serviceIds  branch_services.id values on the page
     * @return array{branchEmployees: Collection<int, Collection<int, array{id: int, name: string, baseCommissionPct: float}>>, employeeCommissions: Collection<int, Collection<int, array{userId: int, commissionPct: float, commissionAmount: float|null}>>, branchAgents: Collection<int, Collection<int, array{id: int, name: string}>>, agentCommissions: mixed}
     */
    public function handle(iterable $branchIds, iterable $serviceIds): array
    {
        $branchIds = collect($branchIds)->unique()->values();
        $serviceIds = collect($serviceIds)->filter()->values()->all();

        $branchEmployees = User::query()
            ->whereIn('branch_id', $branchIds)
            ->where('is_active', true)
            ->whereHas('roles', fn ($q) => $q->where('name', Roles::EMPLOYEE->value))
            ->orderBy('name')
            ->get(['id', 'name', 'branch_id', 'base_commission_pct'])
            ->groupBy('branch_id')
            // Task 277: the base commission for the dialog's "fetch base commissions" button.
            ->map(fn ($rows) => $rows->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'baseCommissionPct' => (float) $u->base_commission_pct])->values());

        $employeeCommissions = UserService::query()
            ->whereIn('branch_service_id', $serviceIds)
            ->get(['branch_service_id', 'user_id', 'commission_override_pct', 'commission_amount'])
            ->groupBy('branch_service_id')
            ->map(fn ($rows) => $rows->map(fn (UserService $r) => [
                'userId' => $r->user_id,
                'commissionPct' => (float) $r->commission_override_pct,
                'commissionAmount' => $r->commission_amount !== null ? (float) $r->commission_amount : null,
            ])->values());

        // Task 153: each branch's agents (linked through agent_branch).
        $branchAgents = Agent::query()
            ->where('is_active', true)
            ->whereHas('agentBranches', fn ($q) => $q->whereIn('branches.id', $branchIds))
            ->with(['agentBranches' => fn ($q) => $q->whereIn('branches.id', $branchIds)->select('branches.id')])
            ->orderBy('name')
            ->get(['id', 'name'])
            ->flatMap(fn (Agent $a) => $a->agentBranches->map(fn (Branch $b) => ['branchId' => $b->id, 'id' => $a->id, 'name' => $a->name]))
            ->groupBy('branchId')
            ->map(fn ($rows) => $rows->map(fn (array $r) => ['id' => $r['id'], 'name' => $r['name']])->values());

        return [
            'branchEmployees' => $branchEmployees,
            'employeeCommissions' => $employeeCommissions,
            'branchAgents' => $branchAgents,
            'agentCommissions' => AgentService::groupedByService($serviceIds),
        ];
    }
}
