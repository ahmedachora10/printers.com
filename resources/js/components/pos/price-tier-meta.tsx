import { tierFor, tierRangeLabel, type PriceTier } from '@/lib/invoice';
import { formatCurrency } from '@/lib/utils';
import { Fragment, type ReactNode } from 'react';

/**
 * "Tier up to 10: 8.00 SAR" under the line — and on hover all the tiers, with the reached one
 * marked (Task 279). The browser's title is enough: no tooltip component for read-only text.
 */
export function priceTierMeta(tiers: PriceTier[] | null | undefined, quantity: number): ReactNode {
    const tier = tierFor(tiers, quantity);
    if (!tiers || !tier) return null;

    const label = (t: PriceTier) => `${tierRangeLabel(tiers, tiers.indexOf(t))}: ${formatCurrency(t.price)}`;
    const all = tiers.length > 1 ? tiers.map((t) => (t === tier ? '✓ ' : '') + label(t)).join('\n') : undefined;

    return (
        <span title={all} className={all && 'cursor-help underline decoration-dotted underline-offset-2'}>
            شريحة {label(tier)}
        </span>
    );
}

/** The parts of the description line separated by "•" — empty ones are dropped. */
export function joinMeta(parts: ReactNode[]): ReactNode {
    return parts.filter(Boolean).map((part, i) => (
        <Fragment key={i}>
            {i > 0 && ' • '}
            {part}
        </Fragment>
    ));
}
