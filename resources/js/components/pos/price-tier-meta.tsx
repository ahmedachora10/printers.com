import { tierFor, tierRangeLabel, type PriceTier } from '@/lib/invoice';
import { formatCurrency } from '@/lib/utils';
import { Fragment, type ReactNode } from 'react';

/**
 * «شريحة حتى 10: 8.00 ر.س» تحت السطر — وعند تمرير الماوس كل الشرائح والمبلوغة
 * معلَّمة (تاسك 279). title المتصفح يكفي: لا مكوّن تلميحٍ لنصٍّ للقراءة.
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

/** أجزاء سطر الوصف بفاصل «•» — الفارغ منها يسقط. */
export function joinMeta(parts: ReactNode[]): ReactNode {
    return parts.filter(Boolean).map((part, i) => (
        <Fragment key={i}>
            {i > 0 && ' • '}
            {part}
        </Fragment>
    ));
}
