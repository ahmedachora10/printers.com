<?php

namespace App\Actions\BranchService;

use App\Actions\UserService\SeedUserServiceCommissionsAction;
use App\Models\BranchService;
use App\Models\ServiceTemplate;
use Illuminate\Support\Facades\DB;

class AttachBranchServiceAction
{
    public function __construct(
        private readonly SeedUserServiceCommissionsAction $seedCommissions,
    ) {}

    /** @param array<string, mixed> $data */
    public function handle(array $data): BranchService
    {
        return DB::transaction(function () use ($data): BranchService {
            $serviceTemplate = ServiceTemplate::findOrFail($data['service_template_id']);

            $serviceTemplate->branches()->attach($data['branch_id'], [
                'product_id' => $data['product_id'] ?? null,
                'base_commission_pct' => $data['base_commission_pct'],
                'max_discount_pct' => $data['max_discount_pct'],
                // Empty = open price on that side; it is not cast to zero, or the ceiling would
                // become zero (a zero floor means "no floor" and is harmless, but consistency is
                // clearer than special-casing).
                'max_selling_price' => $data['max_selling_price'] ?? null,
                'min_selling_price' => $data['min_selling_price'] ?? null,
                'pricing_type' => $data['pricing_type'] ?? 'unit',
                'price_per_sqm' => $data['price_per_sqm'] ?? 0,
                'price_tiers' => $data['price_tiers'] ?? null,
                'agent_commission_per_sqm' => $data['agent_commission_per_sqm'] ?? 0,
                // Cast to JSON by the BranchService pivot model — attach() fills it
                // through `using()`, so the array cast applies here too.
                'note_examples' => $data['note_examples'] ?? [],
                'has_materials' => $data['has_materials'] ?? false,
                'materials_cost' => $data['materials_cost'] ?? 0,
                'is_active' => $data['is_active'] ?? true,
            ]);

            $branchService = BranchService::where('service_template_id', $data['service_template_id'])
                ->where('branch_id', $data['branch_id'])
                ->firstOrFail();

            // Task 85: a new service is born with every branch employee's commission set to their
            // base commission — otherwise it is born with a missing row, i.e. zero percent for
            // everyone, which is exactly what the client complained about.
            $this->seedCommissions->handle($branchService, $data['seed_commission_pct'] ?? null);

            return $branchService;
        });
    }
}
