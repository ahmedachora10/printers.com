<?php

namespace App\Http\Resources\BranchService;

use App\Models\BranchService;
use App\Models\BranchServiceMaterial;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Handles both a BranchService model and a pivot-laden row from the
 * branch <-> serviceTemplate belongsToMany relation.
 *
 * @mixin BranchService
 *
 * @property BranchService|null $pivot
 * @property string|null $name
 */
class BranchServiceResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $hasPivot = $this->pivot !== null;

        return [
            'id' => $hasPivot ? $this->pivot->id : $this->id,
            'branchId' => $hasPivot ? $this->id : $this->branch_id,
            'branchName' => $hasPivot ? $this->name : $this->branch?->name,
            'serviceTemplateId' => $hasPivot ? $this->pivot->service_template_id : $this->service_template_id,
            'serviceTemplateName' => $hasPivot ? null : $this->serviceTemplate?->name,
            'baseCommissionPct' => (float) ($hasPivot ? $this->pivot->base_commission_pct : $this->base_commission_pct),
            'maxDiscountPct' => (float) ($hasPivot ? $this->pivot->max_discount_pct : $this->max_discount_pct),
            // The two selling price limits — null means "open" on that side, so neither is cast to
            // float, or it would become zero and the POS would read it as a real limit.
            'maxSellingPrice' => ($hasPivot ? $this->pivot->max_selling_price : $this->max_selling_price) !== null
                ? (float) ($hasPivot ? $this->pivot->max_selling_price : $this->max_selling_price)
                : null,
            'minSellingPrice' => ($hasPivot ? $this->pivot->min_selling_price : $this->min_selling_price) !== null
                ? (float) ($hasPivot ? $this->pivot->min_selling_price : $this->min_selling_price)
                : null,
            'pricingType' => ($hasPivot ? $this->pivot->pricing_type : $this->pricing_type)?->value ?? 'unit',
            'pricePerSqm' => (float) ($hasPivot ? $this->pivot->price_per_sqm : $this->price_per_sqm),
            'priceTiers' => ($hasPivot ? $this->pivot->price_tiers : $this->price_tiers) ?? [],
            'agentCommissionPerSqm' => (float) ($hasPivot ? $this->pivot->agent_commission_per_sqm : $this->agent_commission_per_sqm),
            'noteExamples' => array_values(($hasPivot ? $this->pivot->note_examples : $this->note_examples) ?? []),
            'hasMaterials' => (bool) ($hasPivot ? $this->pivot->has_materials : $this->has_materials),
            'materialsCost' => (float) ($hasPivot ? $this->pivot->materials_cost : $this->materials_cost),
            // Stock materials (Task 50) — entirely independent of materialsCost above: that is a
            // number deducted from the employee's commission, these are movements deducted from
            // stock.
            'materials' => $hasPivot ? [] : $this->materials
                ->map(fn (BranchServiceMaterial $m) => [
                    'productId' => $m->product_id,
                    'productName' => $m->product?->name,
                    'unitName' => $m->product?->is_sqm ? 'متر مربع' : $m->product?->unit?->name,
                    'qtyPerUnit' => (float) $m->qty_per_unit,
                    'wastePct' => (float) $m->waste_pct,
                ])
                ->values()
                ->all(),
            'isActive' => (bool) ($hasPivot ? $this->pivot->is_active : $this->is_active),
            // Task 116: a template disabled by the super admin blocks selling in all branches
            // whatever the row's status — so the screen says so instead of showing "active" for a
            // service that does not sell. In pivot mode the row is read from the template's side,
            // so its status is the template's own.
            'templateIsActive' => $hasPivot ? true : (bool) ($this->serviceTemplate?->is_active ?? true),
            'createdAt' => ($hasPivot ? $this->pivot->created_at : $this->created_at)?->toISOString(),
            'updatedAt' => ($hasPivot ? $this->pivot->updated_at : $this->updated_at)?->toISOString(),
        ];
    }
}
