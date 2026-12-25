<?php

namespace App\Http\Resources\Invoice;

use App\Models\ProductInvoiceLine;
use App\Models\ServiceInvoiceLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Normalizes ProductInvoiceLine and ServiceInvoiceLine into one shape.
 * Fields that exist on only one of the two line types are declared
 * explicitly as nullable since the mixin union cannot resolve them.
 *
 * @mixin ProductInvoiceLine|ServiceInvoiceLine
 *
 * @property string|null $service_name
 * @property string|null $sku
 * @property string|null $commission_amount
 * @property string|null $width_cm
 * @property string|null $height_cm
 */
class InvoiceLineResource extends JsonResource
{
    /**
     * Task 94: does the reader see the internal cost figures on this line? The decision is made
     * once in InvoiceResource and passed to every line — withheld by default, so a line built
     * outside that context (printing, for example) leaks nothing.
     */
    private bool $showsInternalCosts = false;

    /**
     * Notes 30/10: the line's commission is for the invoice owner and the two managers alone, not
     * the accountant.
     */
    private bool $showsCommission = false;

    public function showingInternalCosts(bool $shows, bool $commission = false): static
    {
        $this->showsInternalCosts = $shows;
        $this->showsCommission = $commission;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $isService = $this->resource instanceof ServiceInvoiceLine;

        return [
            'name' => $this->product_name ?? $this->service_name,
            // Free-text detail; service lines only — product lines have no field.
            'notes' => $isService ? $this->resource->notes : null,
            'sku' => $this->sku,
            'qty' => (float) $this->qty,
            'unitPrice' => (float) $this->unit_price,
            // What the price above measures: 'sqm' a square meter price, 'linear' a linear meter
            // price (Task 80), and null a unit/piece price — as on every product line and every old
            // service line with no column to tell it apart.
            'unitPriceBasis' => $isService && $this->resource->isPricedPerSqm()
                ? $this->resource->unit_price_basis?->value
                : null,
            // Both line types now carry dimensions: a service priced by the meter (Task 44) and a
            // product priced by the meter (Task 51).
            'widthCm' => $this->width_cm !== null ? (float) $this->width_cm : null,
            'heightCm' => $this->height_cm !== null ? (float) $this->height_cm : null,
            // The piece count of a per-meter product line — the quantity above is its total area.
            'pieces' => ! $isService && $this->resource->pieces !== null
                ? (int) $this->resource->pieces
                : null,
            'discountPct' => (float) $this->discount_pct,
            'subtotal' => (float) $this->subtotal,
            // The employee's commission on the line — it used to go out to everyone, and it is an
            // internal figure like the material cost, so it is withheld with it (Task 94).
            'commissionAmount' => $this->showsCommission && $this->commission_amount !== null
                ? (float) $this->commission_amount
                : null,
            // Materials cost: written on the line since Task 7 but never sent from here, so no
            // screen showed it. Per unit, and its total × quantity.
            'materialsCost' => $this->showsInternalCosts && $isService && $this->resource->materials_cost !== null
                ? (float) $this->resource->materials_cost
                : null,
            'materialsTotal' => $this->showsInternalCosts && $isService && $this->resource->materials_total !== null
                ? (float) $this->resource->materials_total
                : null,
            // The tier applied to this line's commission (M15).
            'tierApplied' => $this->showsInternalCosts && $isService && $this->resource->tier_applied !== null
                ? (int) $this->resource->tier_applied
                : null,
            // Task 251: the line's commission owners, each with their commission.
            'lineAgents' => $isService && $this->resource->relationLoaded('lineAgents')
                ? $this->resource->lineAgents->map(fn ($a) => [
                    'name' => $a->agent?->name,
                    'amount' => (float) $a->commission_amount,
                ])->all()
                : [],
        ];
    }
}
