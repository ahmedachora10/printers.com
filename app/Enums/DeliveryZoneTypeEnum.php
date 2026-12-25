<?php

namespace App\Enums;

/**
 * Task 93 — a zone comes in two kinds in one table, because the client asked for "both together":
 *
 *  - `Area`     — a district by name: "Al Narjis district" at 25 SAR. Picked by name, never
 *    measured by
 *                 distance, and its `from_km`/`to_km` are empty.
 *  - `Distance` — a range in kilometers: "0 to 5 km". Picked by name, or the distance is typed
 *                 and it is selected automatically. An empty `to_km` means an open-ended zone
 *                 ("more than 20 km").
 *
 * One table rather than two: both are "a reason that sets a delivery price", and splitting them
 * would have duplicated the fields, the policy and the screen with no difference in behaviour.
 */
enum DeliveryZoneTypeEnum: string
{
    case Area = 'area';
    case Distance = 'distance';

    public function label(): string
    {
        return match ($this) {
            self::Area => 'حي',
            self::Distance => 'مسافة',
        };
    }
}
