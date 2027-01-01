<?php

namespace App\Models;

use App\Enums\ServicePricingTypeEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ServiceInvoiceLine extends Model
{
    protected $fillable = [
        'invoice_id',
        'branch_service_id',
        'service_name',
        'notes',
        'qty',
        'unit_price',
        'width_cm',
        'height_cm',
        'unit_price_basis',
        'discount_pct',
        'subtotal',
        'commission_pct',
        'commission_fixed',
        'commission_amount',
        'materials_cost',
        'materials_total',
        'deduct_materials',
        'is_tahazir',
        'tier_applied',
    ];

    protected $casts = [
        'qty' => 'integer',
        'unit_price' => 'decimal:2',
        'width_cm' => 'decimal:2',
        'height_cm' => 'decimal:2',
        'unit_price_basis' => ServicePricingTypeEnum::class,
        'discount_pct' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'commission_pct' => 'decimal:2',
        'commission_fixed' => 'decimal:2',
        'commission_amount' => 'decimal:2',
        'materials_cost' => 'decimal:2',
        'materials_total' => 'decimal:2',
        'deduct_materials' => 'boolean',
        'is_tahazir' => 'boolean',
        'tier_applied' => 'integer',
    ];

    /**
     * Does unit_price on this line measure a square meter price? True for lines priced by the meter
     * since their price became a meter price (unit_price_basis = sqm), and false for old lines that
     * saved a piece price with no column to tell them apart (null) — so they are shown and read as
     * saved.
     */
    public function isPricedPerSqm(): bool
    {
        return $this->unit_price_basis?->isMeasured() === true;
    }

    /**
     * A single piece's units from the saved dimensions — zero without dimensions.
     *
     * Square multiplies two dimensions, and linear measures one, saved in `width_cm` with
     * `height_cm` empty (Task 80). An old line without `unit_price_basis` is measured by its two
     * dimensions as before: it is a square line by virtue of carrying two dimensions.
     */
    public function areaSqm(): float
    {
        if ($this->width_cm === null) {
            return 0.0;
        }

        if ($this->unit_price_basis === ServicePricingTypeEnum::Linear) {
            return (float) $this->width_cm / 100;
        }

        if ($this->height_cm === null) {
            return 0.0;
        }

        return ((float) $this->width_cm / 100) * ((float) $this->height_cm / 100);
    }

    /**
     * This line's meter price as the POS understands it today. A modern line carries it as is,
     * while an old line carries a piece price, so it is divided by its area — so that a piece price
     * is not read as a meter price and the invoice total does not multiply merely by opening it for
     * editing.
     */
    public function unitPricePerSqm(): float
    {
        $price = (float) $this->unit_price;

        if ($this->isPricedPerSqm()) {
            return $price;
        }

        $area = $this->areaSqm();

        return $area > 0 ? round($price / $area, 2) : $price;
    }

    /**
     * This line's material consumption unit: its area in square meters if it carries dimensions (a
     * meter of vinyl per meter of banner sold), otherwise its piece count. Read from the line's
     * snapshot, not from the service's definition today, so a later pricing change does not rewrite
     * what was sold.
     */
    public function billableQty(): float
    {
        $area = $this->areaSqm();

        return $area > 0 ? round($area * $this->qty, 4) : (float) $this->qty;
    }

    /** @return BelongsTo<ServiceInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(ServiceInvoice::class, 'invoice_id');
    }

    /** @return BelongsTo<BranchService, $this> */
    public function branchService(): BelongsTo
    {
        return $this->belongsTo(BranchService::class);
    }

    /**
     * Task 251: the line's commission owners, each with their terms and amount.
     *
     * @return HasMany<ServiceInvoiceLineAgent, $this>
     */
    public function lineAgents(): HasMany
    {
        return $this->hasMany(ServiceInvoiceLineAgent::class);
    }

    /**
     * Client answers (question 7): the products' share of each service invoice — the sum of its
     * lines for services linked to a product over the sum of its lines. The reports multiply the
     * invoice's money (without shipping) by it, moving the products' share to the products row and
     * leaving the rest for services — a classification that changes no total, and applies
     * retroactively to every invoice.
     *
     * @return Builder rows of (invoice_id, product_factor) — an invoice without a product reads 0
     */
    public static function productShares(): Builder
    {
        return DB::table('service_invoice_lines as psl')
            ->join('branch_services as psb', 'psb.id', '=', 'psl.branch_service_id')
            ->groupBy('psl.invoice_id')
            ->havingRaw('SUM(psl.subtotal) > 0')
            ->select('psl.invoice_id')
            ->selectRaw('SUM(CASE WHEN psb.product_id IS NULL THEN 0 ELSE psl.subtotal END) * 1.0 / SUM(psl.subtotal) as product_factor');
    }
}
