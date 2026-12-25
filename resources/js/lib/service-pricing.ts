import { type ServicePricingType } from '@/types/branch-service';

/**
 * The measuring unit's wording on the service screens, from a single source (Task 80).
 *
 * Per-unit pricing counts pieces, and measured pricing measures: a square meter with two
 * dimensions, and a linear meter with one. The meaning of the number — the price, the material cost
 * and the two selling limits — follows the type, as settled since Task 55, so there is no third
 * column and no label repeated on every screen.
 */

/** Pricing that measures dimensions rather than counting pieces. */
export function isMeasured(type: ServicePricingType): boolean {
    return type !== 'unit';
}

/** The unit suffix as written next to a number: "m²", "m" or nothing. */
export function unitSuffix(type: ServicePricingType): string {
    return type === 'sqm' ? 'م²' : type === 'linear' ? 'م' : '';
}

/** "Per square meter" or "per linear meter" — the measuring unit as read in a field's label. */
export function meterLabel(type: ServicePricingType): string {
    return type === 'linear' ? 'للمتر الطولي' : 'للمتر المربع';
}

/** The pricing type's name as displayed. */
export function pricingTypeLabel(type: ServicePricingType): string {
    return type === 'sqm' ? 'بالمتر المربع' : type === 'linear' ? 'بالمتر الطولي' : 'بالوحدة';
}
