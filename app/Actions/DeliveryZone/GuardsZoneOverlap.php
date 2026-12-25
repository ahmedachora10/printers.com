<?php

namespace App\Actions\DeliveryZone;

use App\Enums\DeliveryZoneTypeEnum;
use App\Models\DeliveryZone;
use Illuminate\Validation\ValidationException;

/**
 * Task 93 — guard against overlapping distance zones.
 *
 * Two active overlapping zones in one branch (0–5 and 3–8) make automatic selection by distance
 * ambiguous: distance 4 falls in both, so the price follows row order rather than a rule anyone
 * understands. Saving is refused on overlap instead of leaving it to chance.
 *
 * Districts do not overlap by nature — they have no range to measure — so they pass unchecked.
 *
 * The range is half-open (`from <= d < to`) as in `DeliveryZone::coversDistance()`, so zones 0–5
 * and 5–10 do **not** overlap: five belongs to the second only.
 */
trait GuardsZoneOverlap
{
    /**
     * @param  array<string, mixed>  $data
     * @param  DeliveryZone|null  $ignore  The row being edited — its overlap with itself is not measured
     */
    protected function assertNoOverlap(array $data, int $branchId, ?DeliveryZone $ignore = null): void
    {
        $type = $data['type'] instanceof DeliveryZoneTypeEnum
            ? $data['type']
            : DeliveryZoneTypeEnum::tryFrom((string) ($data['type'] ?? ''));

        if ($type !== DeliveryZoneTypeEnum::Distance) {
            return;
        }

        // A disabled zone takes no part in automatic selection, so its overlap is harmless.
        if (! ($data['is_active'] ?? true)) {
            return;
        }

        $from = (float) ($data['from_km'] ?? 0);
        $to = isset($data['to_km']) && $data['to_km'] !== null && $data['to_km'] !== ''
            ? (float) $data['to_km']
            : null;

        $existing = DeliveryZone::query()
            ->where('branch_id', $branchId)
            ->where('type', DeliveryZoneTypeEnum::Distance->value)
            ->where('is_active', true)
            ->when($ignore !== null, fn ($q) => $q->whereKeyNot($ignore->id))
            ->get();

        foreach ($existing as $zone) {
            $otherFrom = (float) $zone->from_km;
            $otherTo = $zone->to_km !== null ? (float) $zone->to_km : null;

            // Two half-open ranges overlap when each starts before the other ends. An empty end =
            // infinity.
            $startsBeforeOtherEnds = $otherTo === null || $from < $otherTo;
            $otherStartsBeforeEnds = $to === null || $otherFrom < $to;

            if ($startsBeforeOtherEnds && $otherStartsBeforeEnds) {
                throw ValidationException::withMessages([
                    'from_km' => "المدى يتداخل مع شريحة \"{$zone->name}\" ({$zone->rangeLabel()}). عدّل الحدود أو عطّل تلك الشريحة.",
                ]);
            }
        }
    }
}
