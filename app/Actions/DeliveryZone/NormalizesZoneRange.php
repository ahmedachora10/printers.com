<?php

namespace App\Actions\DeliveryZone;

use App\Enums\DeliveryZoneTypeEnum;

/**
 * A district row measures no distance, so its bounds are cleared here once before saving — and not
 * left to the UI: a user switching the type from "distance" to "district" after typing the bounds
 * would have stored a district row with a meaningless range, which `coversDistance()` would read
 * some day.
 */
trait NormalizesZoneRange
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalizeRange(array $data): array
    {
        $type = $data['type'] instanceof DeliveryZoneTypeEnum
            ? $data['type']
            : DeliveryZoneTypeEnum::tryFrom((string) ($data['type'] ?? ''));

        if ($type !== DeliveryZoneTypeEnum::Distance) {
            $data['from_km'] = null;
            $data['to_km'] = null;

            return $data;
        }

        // An empty string from a field left blank is not zero — an open-ended zone has a `null`
        // end, and that is the difference between "up to zero" and "no end".
        $data['to_km'] = isset($data['to_km']) && $data['to_km'] !== '' ? $data['to_km'] : null;

        return $data;
    }
}
