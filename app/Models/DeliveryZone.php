<?php

namespace App\Models;

use App\Enums\DeliveryZoneTypeEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Task 93 — a delivery price zone: a named district or a range in kilometers.
 *
 * The zone's price — like every price in the system (Task 37) — **includes VAT**: it is written as
 * read on the invoice, and VAT is extracted from within it, not added on top.
 */
class DeliveryZone extends Model
{
    use HasFactory, LogsActivity, SoftDeletes;

    protected $fillable = [
        'branch_id',
        'type',
        'name',
        'from_km',
        'to_km',
        'price',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'type' => DeliveryZoneTypeEnum::class,
        'from_km' => 'decimal:2',
        'to_km' => 'decimal:2',
        'price' => 'decimal:2',
        'sort_order' => 'integer',
        'is_active' => 'boolean',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * The display order in the picker and on the management screen: districts first since they are
     * the most common route in practice, then distance zones in ascending order of their lower
     * bound.
     *
     * @param  Builder<DeliveryZone>  $query
     */
    public function scopeOrdered($query)
    {
        return $query
            ->orderBy('type')          // 'area' comes before 'distance' alphabetically — which is what we want
            ->orderBy('sort_order')
            ->orderByRaw('COALESCE(from_km, 0)')
            ->orderBy('name');
    }

    /** The range written for reading: "0 – 5 km" or "more than 20 km". */
    public function rangeLabel(): ?string
    {
        if ($this->type !== DeliveryZoneTypeEnum::Distance) {
            return null;
        }

        $from = (float) $this->from_km;

        if ($this->to_km === null) {
            return "أكثر من {$from} كم";
        }

        $to = (float) $this->to_km;

        return "{$from} – {$to} كم";
    }

    /**
     * Does this zone cover a given distance? The lower bound is inclusive and the upper is
     * exclusive (`from <= d < to`) so that distance 5 does not fall in two zones at once; an open
     * zone (`to_km === null`) covers everything above its bound.
     *
     * A district row is never measured by distance, so it always returns `false`.
     */
    public function coversDistance(float $km): bool
    {
        if ($this->type !== DeliveryZoneTypeEnum::Distance || $this->from_km === null) {
            return false;
        }

        if ($km < (float) $this->from_km) {
            return false;
        }

        return $this->to_km === null || $km < (float) $this->to_km;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->useLogName('shipping');
    }

    /**
     * The branch's active delivery price zones, sorted: districts first, then distances — districts
     * first since they are the most common route in the POS.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function posOptions(?int $branchId): Collection
    {
        if ($branchId === null) {
            return collect();
        }

        return DeliveryZone::query()
            ->where('branch_id', $branchId)
            ->where('is_active', true)
            ->ordered()
            ->get()
            ->map(fn (DeliveryZone $zone) => [
                'id' => $zone->id,
                'name' => $zone->name,
                'type' => $zone->type->value,
                'fromKm' => $zone->from_km !== null ? (float) $zone->from_km : null,
                'toKm' => $zone->to_km !== null ? (float) $zone->to_km : null,
                'rangeLabel' => $zone->rangeLabel(),
                'price' => (float) $zone->price,
            ]);
    }
}
