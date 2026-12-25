<?php

namespace App\Models;

use App\Enums\IncentiveBonusTypeEnum;
use App\Enums\IncentivePlanStatusEnum;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\IncentivePlanFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * A monthly sales target for an employee. When their service sales reach the
 * target the plan becomes payable for the configured bonus.
 */
class IncentivePlan extends Model
{
    /** @use HasFactory<IncentivePlanFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'branch_id',
        'period_month',
        'period_year',
        'target_amount',
        'bonus_type',
        'bonus_value',
        'tiers',
        'achieved_amount',
        'carry_due',
        'carry_settled',
        'status',
        'notes',
    ];

    protected $casts = [
        'period_month' => 'integer',
        'period_year' => 'integer',
        'target_amount' => 'decimal:2',
        'bonus_type' => IncentiveBonusTypeEnum::class,
        'bonus_value' => 'decimal:2',
        'achieved_amount' => 'decimal:2',
        'carry_due' => 'decimal:2',
        'carry_settled' => 'decimal:2',
        'status' => IncentivePlanStatusEnum::class,
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return HasMany<BonusPayment, $this> */
    public function bonusPayments(): HasMany
    {
        return $this->hasMany(BonusPayment::class);
    }

    /**
     * Task 283: the employee's plans that owe something to be deducted from their next bonus.
     *
     * @return HasMany<IncentivePlan, $this>
     */
    public function carriers(): HasMany
    {
        return $this->hasMany(self::class, 'user_id', 'user_id')->where('carry_due', '>', 0);
    }

    /**
     * The plans falling within a date range.
     *
     * A plan is a month, not a day, so there is no date column to compare with. The comparison is
     * therefore on the key `year×100 + month` — which is exactly `Ym` — so the 08/2026 plan is
     * included as long as the range touches any day of August, and no month is dropped because the
     * range started in its middle.
     *
     * @param  Builder<self>  $query
     */
    public function scopeInPeriodRange(Builder $query, ?CarbonInterface $from, ?CarbonInterface $to): void
    {
        $key = '(period_year * 100 + period_month)';

        $query
            ->when($from, fn (Builder $q) => $q->whereRaw($key.' >= ?', [(int) $from->format('Ym')]))
            ->when($to, fn (Builder $q) => $q->whereRaw($key.' <= ?', [(int) $to->format('Ym')]));
    }

    /**
     * Task 105: the plan's tiers `[{threshold, value}]` in ascending order of threshold.
     *
     * A plan with no stored tiers (every plan before the task) has the target and bonus as its
     * single tier. Writing copies the lowest tier to `target_amount`/`bonus_value`, so the target
     * remains "the least at which the employee earns a bonus" for every old reader.
     *
     * @return Attribute<array<int, array{threshold: string, value: string}>, array<int, array{threshold: mixed, value: mixed}>>
     */
    protected function tiers(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value, array $attributes) => $value
                ? json_decode($value, true)
                : [['threshold' => (string) ($attributes['target_amount'] ?? '0'), 'value' => (string) ($attributes['bonus_value'] ?? '0')]],
            set: function (array $tiers) {
                $tiers = collect($tiers)
                    ->map(fn (array $t) => ['threshold' => number_format((float) $t['threshold'], 2, '.', ''), 'value' => number_format((float) $t['value'], 2, '.', '')])
                    ->sortBy(fn (array $t) => (float) $t['threshold'])
                    ->values()
                    ->all();

                return [
                    'tiers' => json_encode($tiers),
                    'target_amount' => $tiers[0]['threshold'],
                    'bonus_value' => $tiers[0]['value'],
                ];
            },
        );
    }

    public function isMultiTier(): bool
    {
        return count($this->tiers) > 1;
    }

    public function periodEnded(): bool
    {
        return CarbonImmutable::create($this->period_year, $this->period_month, 1)->endOfMonth()->isPast();
    }

    /**
     * The highest tier the achieved amount reached, and its number from 1 — or null if it did not
     * reach the lowest.
     *
     * @return array{number: int, threshold: float, value: float}|null
     */
    public function reachedTier(): ?array
    {
        $n = array_key_last($this->reachedTiers());

        return $n === null ? null : ['number' => $n, 'threshold' => (float) $this->tiers[$n - 1]['threshold'], 'value' => (float) $this->tiers[$n - 1]['value']];
    }

    public function isTargetMet(): bool
    {
        return $this->reachedTier() !== null;
    }

    /**
     * Task 214: every tier the achieved amount reaches **now**, keyed by its number from 1. A
     * refund that brought the achieved amount below a threshold drops it.
     *
     * @return array<int, array{threshold: string, value: string}>
     */
    public function reachedTiers(): array
    {
        return array_filter(
            array_combine(range(1, count($this->tiers)), $this->tiers),
            fn (array $tier) => (float) $this->achieved_amount >= (float) $tier['threshold'],
        );
    }

    /** @return list<int> the numbers of the paid tiers. */
    public function paidTierNumbers(): array
    {
        return $this->bonusPayments->pluck('tier_number')->all();
    }

    /**
     * Task 230: what is paid now = the highest reached tier's bonus − what was paid for the plan.
     * 100 was paid, then they reached the third (600) ⇒ 500. What was overpaid before the task (the
     * accumulation in 214) counts as paid and is not reclaimed.
     */
    public function payableNow(): float
    {
        return max(0.0, -$this->paidOver());
    }

    /** What is due at the current achieved amount: the highest reached tier's bonus, otherwise zero. */
    public function due(): float
    {
        return $this->isTargetMet() ? $this->bonusAmount() : 0.0;
    }

    /**
     * What was paid (and what was settled by carrying over, Task 283) minus what is due: positive =
     * overpaid, negative = something is left to pay.
     */
    public function paidOver(): float
    {
        return round((float) $this->bonusPayments->sum('amount') + (float) $this->carry_settled - $this->due(), 2);
    }

    /**
     * The plans whose carry-over is deducted from this one: ended months, oldest first.
     *
     * @return Collection<int, IncentivePlan>
     */
    public function deductibleCarriers(): Collection
    {
        return $this->carriers
            ->filter(fn (self $plan) => $plan->id !== $this->id && $plan->periodEnded())
            ->sortBy(fn (self $plan) => $plan->period_year * 100 + $plan->period_month)
            ->values();
    }

    /** What is deducted from paying this plan now. */
    public function carryDeduction(): float
    {
        $payable = $this->payableNow();

        return $payable > 0 ? min($payable, round((float) $this->deductibleCarriers()->sum('carry_due'), 2)) : 0.0;
    }

    /**
     * Nothing further to pay: the last tier's due was paid, or the month ended and what the reached
     * tier earns was paid.
     */
    public function isFullyPaid(): bool
    {
        $final = $this->periodEnded() || ($this->reachedTier()['number'] ?? 0) === count($this->tiers);

        return $this->paidTierNumbers() !== [] && $final && $this->payableNow() == 0;
    }

    /**
     * The threshold of the highest paid tier — the achieved amount dropping below it is a shortfall
     * to alert on.
     */
    public function paidThreshold(): float
    {
        return (float) collect($this->paidTierNumbers())
            ->map(fn (int $n) => (float) ($this->tiers[$n - 1]['threshold'] ?? 0))
            ->max();
    }

    /**
     * A specific tier's bonus: a fixed value for `fixed`, or a percentage **of the tier's
     * threshold** for `percentage`.
     *
     * Task 73: the percentage used to be taken from `achieved_amount`, which made the bonus a
     * commission on sales rather than a reward for reaching an agreed target — whoever exactly hit
     * the target was paid *less* than whoever overshot it. A target of 20,000 at 10% is 2,000, for
     * everyone who reaches it. Task 105 keeps that rule per tier: 1000/1% and 2000/2% with 2,900
     * achieved pay 2% of 2,000 = 40.
     *
     * @param  array{threshold: float|string, value: float|string}  $tier
     */
    public function tierBonus(array $tier): float
    {
        return match ($this->bonus_type) {
            IncentiveBonusTypeEnum::Fixed => (float) $tier['value'],
            IncentiveBonusTypeEnum::Percentage => round((float) $tier['threshold'] * (float) $tier['value'] / 100, 2),
        };
    }

    /**
     * The bonus due now. Task 230: the bonus of the **highest reached tier alone** — no
     * accumulation (100/300/600 ⇒ 600, not 1,000; reverses Task 214). Before the lowest is reached,
     * the lowest's bonus is shown — what they will get on reaching it.
     */
    public function bonusAmount(): float
    {
        return $this->tierBonus($this->reachedTier() ?? $this->tiers[0]);
    }
}
