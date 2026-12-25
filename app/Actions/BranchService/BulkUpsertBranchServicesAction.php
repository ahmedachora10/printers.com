<?php

namespace App\Actions\BranchService;

use App\Models\BranchService;
use App\Models\ServiceTemplate;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Attach/update a template on several branches at once. An already attached branch gets only the
 * columns of the selected groups and keeps its other values; an unattached one is attached with the
 * full values (unselected groups arrive copied from the source branch in the UI).
 */
class BulkUpsertBranchServicesAction
{
    /**
     * Groups applied together, so that merging never yields a floor above the ceiling or a pricing
     * type without a price.
     */
    public const GROUPS = [
        'base_commission_pct' => ['base_commission_pct'],
        'max_discount_pct' => ['max_discount_pct'],
        'pricing' => ['pricing_type', 'price_per_sqm', 'agent_commission_per_sqm'],
        'price_bounds' => ['max_selling_price', 'min_selling_price'],
        'price_tiers' => ['price_tiers'],
        'note_examples' => ['note_examples'],
        'materials' => ['has_materials', 'materials_cost'],
        'is_active' => ['is_active'],
    ];

    public function __construct(
        private readonly AttachBranchServiceAction $attach,
        private readonly UpdateBranchServiceAction $update,
    ) {}

    /**
     * @param  array<int, int>  $branchIds
     * @param  array<int, string>  $groups
     * @param  array<string, mixed>  $values
     */
    public function handle(ServiceTemplate $template, array $branchIds, array $groups, array $values): void
    {
        $columns = Arr::flatten(Arr::only(self::GROUPS, $groups));

        DB::transaction(function () use ($template, $branchIds, $columns, $values): void {
            $existing = BranchService::where('service_template_id', $template->id)
                ->whereIn('branch_id', $branchIds)
                ->get()
                ->keyBy('branch_id');

            foreach ($branchIds as $branchId) {
                if ($service = $existing->get($branchId)) {
                    $this->update->handle($service, Arr::only($values, $columns));

                    continue;
                }

                $this->attach->handle([...$values, 'service_template_id' => $template->id, 'branch_id' => $branchId]);
            }
        });
    }
}
