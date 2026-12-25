<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One of a branch service's materials: a stock product the service consumes, and the quantity
 * consumed per billed unit on the line (a piece for a service sold by the piece, a square meter for
 * one priced by the meter). Approving the service invoice deducts it from stock and returning the
 * invoice restores it.
 *
 * @property float $qty_per_unit
 * @property float $waste_pct
 */
class BranchServiceMaterial extends Model
{
    protected $fillable = [
        'branch_service_id',
        'product_id',
        'qty_per_unit',
        'waste_pct',
    ];

    protected $casts = [
        'qty_per_unit' => 'float',
        'waste_pct' => 'float',
    ];

    /**
     * The quantity actually drawn from stock against the service's billed units: the defined
     * quantity multiplied by the line quantity, plus waste. This is the only formula in the system
     * — read by the deduction at approval, the sufficiency check and the POS alike, so the preview
     * does not drift from what happens in stock.
     */
    public function consumptionFor(float $billableQty): float
    {
        return round($this->qty_per_unit * $billableQty * (1 + $this->waste_pct / 100), 2);
    }

    /** @return BelongsTo<BranchService, $this> */
    public function branchService(): BelongsTo
    {
        return $this->belongsTo(BranchService::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
