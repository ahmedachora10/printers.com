<?php

namespace App\Support;

/**
 * Task 241 — pricing tiers by quantity, on a service and on a product.
 *
 * A tier is {to, price, min_price, max_price}: "to" is the upper bound (the last may be null =
 * "more than"), and "from" is not stored — a tier starts right after the previous "to" (client
 * answer: 10.5 m between "≤10" and "≤20" is in the second). The reached tier's price applies to the
 * line's **whole** quantity, and each line is computed on its own; the quantity for a measured one
 * is its total area or length.
 *
 * Its only counterpart in the UI is tierFor() in resources/js/lib/invoice.ts.
 */
final class PriceTiers
{
    /**
     * The tier the quantity falls in: the first tier whose "to" is ≥ the quantity, and anything
     * above the last takes the last. null without tiers.
     *
     * @param  list<array{to: ?float, price: float, min_price: ?float, max_price: ?float}>|null  $tiers
     * @return array{to: ?float, price: float, min_price: ?float, max_price: ?float}|null
     */
    public static function tierFor(?array $tiers, float $quantity): ?array
    {
        if (empty($tiers)) {
            return null;
        }

        foreach ($tiers as $tier) {
            if ($tier['to'] === null || $quantity <= (float) $tier['to']) {
                return $tier;
            }
        }

        return $tiers[array_key_last($tiers)];
    }

    /**
     * Is the tier's price within its limits — its own if set, otherwise the service's ($min/$max,
     * where zero or null = open)? Outside them it could not be sold at its own price.
     *
     * @param  array{price: mixed, min_price?: ?float, max_price?: ?float}  $tier
     */
    public static function withinLimits(array $tier, ?float $min, ?float $max): bool
    {
        $price = (float) $tier['price'];

        return $price >= ($tier['min_price'] ?? $min ?? 0) && $price <= ($tier['max_price'] ?? ($max ?: INF));
    }

    /**
     * What arrives from the form: empty rows are dropped, numbers are read as numbers, and the
     * order is by "to" (one without "to" last). It is stored this way so tierFor() reads it without
     * conversion.
     *
     * @return list<array{to: ?float, price: mixed, min_price: ?float, max_price: ?float}>|null
     */
    public static function normalize(mixed $tiers): ?array
    {
        if (! is_array($tiers)) {
            return null;
        }

        $number = fn ($value) => is_numeric($value) ? round((float) $value, 2) : null;

        $rows = collect($tiers)
            ->filter(fn ($row) => is_array($row) && collect($row)->filter(fn ($v) => $v !== null && $v !== '')->isNotEmpty())
            ->map(fn (array $row) => [
                'to' => $number($row['to'] ?? null),
                'price' => is_numeric($row['price'] ?? null) ? round((float) $row['price'], 2) : ($row['price'] ?? null),
                'min_price' => $number($row['min_price'] ?? null),
                'max_price' => $number($row['max_price'] ?? null),
            ])
            ->sortBy(fn (array $row) => $row['to'] ?? INF)
            ->values()
            ->all();

        return $rows === [] ? null : $rows;
    }
}
