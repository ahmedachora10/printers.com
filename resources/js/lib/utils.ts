import { type ClassValue, clsx } from 'clsx';
import { twMerge } from 'tailwind-merge';

export function cn(...inputs: ClassValue[]) {
    return twMerge(clsx(inputs));
}

export const formatNumber = (num: number): string => {
    return new Intl.NumberFormat('en-US').format(num);
};

export const formatCurrency = (amount: number, currency = 'SAR'): string => {
    return new Intl.NumberFormat('en-US', {
        style: 'currency',
        currency,
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }).format(amount);
};

/**
 * A stock quantity: decimal since Task 51, but mostly whole numbers. Written as it is read — "3",
 * "0.5" and "12.25", not "3.00". Matches App\Support\Quantity on the server.
 */
export const formatQty = (qty: number): string => {
    return String(Math.round((qty + Number.EPSILON) * 100) / 100);
};

/**
 * Customer-facing money: `1,234.50` followed by the Arabic SAR abbreviation (the catalogue /
 * price-list style).
 */
export const formatSar = (amount: number): string => {
    return `${amount.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} ر.س`;
};

export const formatDate = (date: string | Date, locale: string = 'ar'): string => {
    const dateObj = typeof date === 'string' ? new Date(date) : date;
    return new Intl.DateTimeFormat(locale === 'ar' ? 'ar-u-nu-latn' : 'en-US', {
        year: 'numeric',
        month: 'long',
        day: 'numeric',
    }).format(dateObj);
};

const pad = (n: number): string => String(n).padStart(2, '0');

/** The date in the system's adopted format: DD/MM/YYYY with latin digits. */
export const formatDateNumeric = (date: string | Date): string => {
    const d = typeof date === 'string' ? new Date(date) : date;
    return `${pad(d.getDate())}/${pad(d.getMonth() + 1)}/${d.getFullYear()}`;
};

/** A date with its time: `DD/MM/YYYY — HH:MM` (the delivery date is shown in this format). */
export const formatDateTimeNumeric = (date: string | Date): string => {
    const d = typeof date === 'string' ? new Date(date) : date;
    return `${formatDateNumeric(d)} — ${pad(d.getHours())}:${pad(d.getMinutes())}`;
};

export const formatTime = (date: string | Date, locale: string = 'ar'): string => {
    const dateObj = typeof date === 'string' ? new Date(date) : date;
    return new Intl.DateTimeFormat(locale === 'ar' ? 'ar-u-nu-latn' : 'en-US', {
        hour: '2-digit',
        minute: '2-digit',
    }).format(dateObj);
};

export const formatDateTime = (date: string | Date, locale: string = 'ar'): string => {
    const dateObj = typeof date === 'string' ? new Date(date) : date;
    return new Intl.DateTimeFormat(locale === 'ar' ? 'ar-u-nu-latn' : 'en-US', {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    }).format(dateObj);
};

/**
 * Today as YYYY-MM-DD in the device's timezone, not UTC — after midnight in Riyadh UTC is still
 * yesterday.
 */
export const todayIso = (): string => new Date().toLocaleDateString('en-CA');

/** YYYY-MM-DD ± days, without a timezone shift. */
export const shiftDay = (date: string, days: number): string => {
    const d = new Date(`${date}T00:00:00Z`);
    d.setUTCDate(d.getUTCDate() + days);
    return d.toISOString().slice(0, 10);
};

/**
 * Task 266: the balance color — gray for an unlinked branch (null), red when out, orange at the
 * minimum or below, yellow up to the minimum + the alert percentage from the settings (50% by
 * default: a minimum of 30 ⇒ yellow up to 45), otherwise green.
 */
export const stockTone = (stock: number | null, min: number, warnPct: number): string =>
    stock === null
        ? 'text-muted-foreground'
        : stock <= 0
          ? 'text-red-600'
          : stock <= min
            ? 'text-orange-600'
            : stock <= min * (1 + warnPct / 100)
              ? 'text-amber-500'
              : 'text-emerald-600';

/** Task 228: the color of the days left in the branch's subscription — red ≤ 7, amber ≤ 30. */
export const subscriptionTone = (days: number): string | undefined => (days <= 7 ? 'text-red-600' : days <= 30 ? 'text-amber-600' : undefined);

/**
 * Task 288: the POS search by name, SKU or barcode — the first 8. A whole code comes first, before
 * `rank`, because a barcode reader types the code and presses Enter: "33" must not pick "133".
 */
export function searchPosItems<T extends { name: string; sku: string | null; barcode: string | null }>(
    items: T[],
    search: string,
    rank: (item: T) => number = () => 0,
): T[] {
    const term = search.trim().toLowerCase();
    if (!term) return [];
    const texts = (item: T) => [item.name, item.sku, item.barcode].map((text) => (text ?? '').toLowerCase());
    const isExact = (item: T) => Number(texts(item).slice(1).includes(term));

    return items
        .filter((item) => texts(item).some((text) => text.includes(term)))
        .sort((a, b) => isExact(b) - isExact(a) || rank(b) - rank(a))
        .slice(0, 8);
}
