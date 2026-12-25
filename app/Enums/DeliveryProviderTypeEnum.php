<?php

namespace App\Enums;

/**
 * Task 93 — the delivery provider type: an individual driver or a delivery company.
 *
 * The `Delivery*` naming is safe here because it is on a new separate entity, unlike the invoice
 * columns, which are named `shipping_*` — `delivery_at` and `DeliveryStatusEnum` are taken by the
 * date of **handing the work over** to the customer (Task 31), not shipping it to them.
 */
enum DeliveryProviderTypeEnum: string
{
    case Driver = 'driver';
    case Company = 'company';

    public function label(): string
    {
        return match ($this) {
            self::Driver => 'سائق',
            self::Company => 'شركة توصيل',
        };
    }
}
