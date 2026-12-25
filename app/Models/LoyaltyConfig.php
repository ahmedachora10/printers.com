<?php

namespace App\Models;

use App\Enums\CustomerTierEnum;
use Database\Factories\LoyaltyConfigFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LoyaltyConfig extends Model
{
    /** @use HasFactory<LoyaltyConfigFactory> */
    use HasFactory;

    protected $table = 'loyalty_config';

    protected $fillable = [
        'branch_id',
        'earning_rate',
        'redemption_rate',
        'min_redemption_points',
        'expiry_months',
        'bronze_threshold',
        'silver_threshold',
        'gold_threshold',
        'bronze_discount_pct',
        'silver_discount_pct',
        'gold_discount_pct',
        'is_active',
    ];

    /**
     * The defaults are deliberately repeated here even though they are on the table's columns: a
     * row created by `firstOrCreate` comes back with **empty** attributes in memory — the table's
     * defaults are only read by a fresh fetch. The effect was that the first paid invoice in a new
     * branch earned no points at all (`! $config->is_active` holds for null), and without this list
     * the tier thresholds would have become zeros, so every customer would have earned the gold
     * tier.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'earning_rate' => 1,
        'redemption_rate' => 100,
        'min_redemption_points' => 500,
        'expiry_months' => null,
        'bronze_threshold' => 500,
        'silver_threshold' => 2000,
        'gold_threshold' => 5000,
        'bronze_discount_pct' => 2,
        'silver_discount_pct' => 5,
        'gold_discount_pct' => 8,
        'is_active' => true,
    ];

    protected $casts = [
        'earning_rate' => 'decimal:4',
        'redemption_rate' => 'decimal:4',
        'min_redemption_points' => 'integer',
        'expiry_months' => 'integer',
        'bronze_threshold' => 'decimal:2',
        'silver_threshold' => 'decimal:2',
        'gold_threshold' => 'decimal:2',
        'bronze_discount_pct' => 'decimal:2',
        'silver_discount_pct' => 'decimal:2',
        'gold_discount_pct' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    /**
     * The active loyalty configuration for a branch, creating it from the
     * column defaults on first use so the program runs out of the box.
     */
    public static function forBranch(int $branchId): self
    {
        return static::firstOrCreate(['branch_id' => $branchId]);
    }

    /**
     * The tier a cumulative spend earns under this branch's thresholds.
     *
     * The only derivation of the tier in the whole system — read by earning, both reversal paths
     * and the recalculation command, so the rule is not scattered over four places.
     *
     * Reaching the threshold is enough (`>=`): whoever spent 500 reaches a 500 threshold. Spend is
     * measured **including VAT**, as the customer reads it on their invoice — unlike points, which
     * are computed net of VAT.
     */
    public function tierForSpend(float $spend): CustomerTierEnum
    {
        return match (true) {
            $spend >= (float) $this->gold_threshold => CustomerTierEnum::Gold,
            $spend >= (float) $this->silver_threshold => CustomerTierEnum::Silver,
            $spend >= (float) $this->bronze_threshold => CustomerTierEnum::Bronze,
            default => CustomerTierEnum::None,
        };
    }

    /**
     * The automatic discount percentage granted to a customer of the given
     * loyalty tier. Untiered customers get nothing.
     */
    public function discountPctForTier(CustomerTierEnum $tier): float
    {
        return (float) match ($tier) {
            CustomerTierEnum::Bronze => $this->bronze_discount_pct,
            CustomerTierEnum::Silver => $this->silver_discount_pct,
            CustomerTierEnum::Gold => $this->gold_discount_pct,
            CustomerTierEnum::None => 0,
        };
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
