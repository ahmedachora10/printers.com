<?php

namespace App\Actions\AgentService;

use App\Models\AgentService;
use Illuminate\Support\Facades\DB;

class SyncAgentServiceCommissionsAction
{
    /**
     * Task 153 — writes (or clears) an agent's commission on a branch service. A null type deletes
     * the row, so the employee goes back to typing the commission manually in the POS. Each row
     * carries both ids, so it serves the service dialog and the agent dialog alike.
     *
     * @param  list<array{agent_id: int, branch_service_id: int, commission_type: ?string, commission_value: ?float}>  $rows
     */
    public function handle(array $rows): void
    {
        DB::transaction(function () use ($rows): void {
            foreach ($rows as $row) {
                $key = ['agent_id' => $row['agent_id'], 'branch_service_id' => $row['branch_service_id']];

                // A missing key counts as an empty value: the request accepts a nullable type.
                if (($row['commission_type'] ?? null) === null) {
                    AgentService::query()->where($key)->delete();

                    continue;
                }

                AgentService::query()->updateOrCreate($key, [
                    'commission_type' => $row['commission_type'],
                    'commission_value' => $row['commission_value'],
                ]);
            }
        });
    }
}
