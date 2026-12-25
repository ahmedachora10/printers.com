<?php

namespace App\Actions\ServiceTemplate;

use App\Actions\UserService\SeedUserServiceCommissionsAction;
use App\Models\AgentService;
use App\Models\BranchService;
use App\Models\ServiceTemplate;
use App\Models\UserService;
use Illuminate\Support\Facades\DB;

/**
 * Task 83: a full copy of the template — with its branches, each one's terms and its employees'
 * commissions.
 *
 * The need comes from the screenshot itself: eight "roll-up stand" rows differing only in the size
 * inside the name, all linked to three branches. What it spares is relinking and its terms, not
 * typing the name — so the copy starts **inactive** and the user is asked to name it.
 */
class DuplicateServiceTemplateAction
{
    /** The suffix that marks a copy, with a number appended when copied repeatedly. */
    private const SUFFIX = '— نسخة';

    public function handle(ServiceTemplate $template): ServiceTemplate
    {
        return DB::transaction(function () use ($template): ServiceTemplate {
            $copy = $template->replicate(['created_at', 'updated_at']);
            $copy->name = $this->availableName($template->name);
            // Inactive on purpose: a copy named "… — copy" does not show in the POS.
            $copy->is_active = false;
            // The same order as the original, so the copy lands next to it rather than at the end
            // of the list (Task 82).
            $copy->save();

            foreach ($template->branches()->get() as $branch) {
                /** @var BranchService $source */
                $source = $branch->pivot;

                $copy->branches()->attach($branch->id, [
                    'base_commission_pct' => $source->base_commission_pct,
                    'max_discount_pct' => $source->max_discount_pct,
                    'max_selling_price' => $source->max_selling_price,
                    'min_selling_price' => $source->min_selling_price,
                    'pricing_type' => $source->pricing_type?->value,
                    'price_per_sqm' => $source->price_per_sqm,
                    'price_tiers' => $source->price_tiers,
                    'agent_commission_per_sqm' => $source->agent_commission_per_sqm,
                    'note_examples' => $source->note_examples ?? [],
                    'has_materials' => $source->has_materials,
                    'materials_cost' => $source->materials_cost,
                    'is_active' => $source->is_active,
                ]);

                $new = BranchService::query()
                    ->where('service_template_id', $copy->id)
                    ->where('branch_id', $branch->id)
                    ->firstOrFail();

                $this->copyEmployeeRates($source->id, $new->id);
                $this->copyAgentRates($source->id, $new->id);
            }

            return $copy;
        });
    }

    /**
     * Employee commissions are copied as is: the copy is the original's twin and its employees are
     * the same.
     *
     * ⚠️ {@see SeedUserServiceCommissionsAction} (Task 85) is not called here: that one writes the
     * base commission for all branch employees on a **new service**, whereas here an employee
     * without a row on the original was excluded on purpose — so they stay excluded on the twin
     * instead of gaining a rate they never had on the original.
     */
    private function copyEmployeeRates(int $sourceBranchServiceId, int $newBranchServiceId): void
    {
        $rows = UserService::query()
            ->where('branch_service_id', $sourceBranchServiceId)
            ->get(['user_id', 'commission_override_pct'])
            ->map(fn (UserService $rate) => [
                'user_id' => $rate->user_id,
                'branch_service_id' => $newBranchServiceId,
                'commission_override_pct' => $rate->commission_override_pct,
                'created_at' => now(),
                'updated_at' => now(),
            ])
            ->all();

        if ($rows !== []) {
            UserService::query()->insert($rows);
        }
    }

    /** Task 153: and the set agent commissions too — the twin locks what the original locked. */
    private function copyAgentRates(int $sourceBranchServiceId, int $newBranchServiceId): void
    {
        $rows = AgentService::query()
            ->where('branch_service_id', $sourceBranchServiceId)
            ->get()
            ->map(fn (AgentService $rate) => [
                'agent_id' => $rate->agent_id,
                'branch_service_id' => $newBranchServiceId,
                'commission_type' => $rate->commission_type->value,
                'commission_value' => $rate->commission_value,
                'created_at' => now(),
                'updated_at' => now(),
            ])
            ->all();

        if ($rows !== []) {
            AgentService::query()->insert($rows);
        }
    }

    /**
     * "Name — copy", and if taken then "— copy 2" and so on. There is no unique constraint in the
     * database, but two identical names on one screen are a defect in themselves.
     */
    private function availableName(string $name): string
    {
        $base = trim($name).' '.self::SUFFIX;
        $taken = ServiceTemplate::query()
            ->where('name', 'like', $base.'%')
            ->pluck('name')
            ->all();

        if (! in_array($base, $taken, true)) {
            return $base;
        }

        $index = 2;

        while (in_array($base.' '.$index, $taken, true)) {
            $index++;
        }

        return $base.' '.$index;
    }
}
