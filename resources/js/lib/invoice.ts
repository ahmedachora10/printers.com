import { type Invoice, type InvoiceListItem } from '@/types/invoice';
import { type PosInvoice } from '@/types/pos';
import { formatCurrency } from '@/lib/utils';

type DocumentSource = Pick<Invoice | InvoiceListItem | PosInvoice, 'status' | 'customerTaxNumber'>;

export interface InvoiceDocument {
    /** The document's name as shown in the header and the page title */
    title: string;
    /** Not approved yet: a non-binding document carrying none of a tax invoice's elements */
    isQuotation: boolean;
    /** The notice printed under the title, if any */
    disclaimer: string | null;
}

/** What the line's price measures: a square meter, a linear meter, or a piece (null). */
export type LineUnitPriceBasis = 'sqm' | 'linear' | null;

/** The measuring unit's suffix as written next to a number. */
export function unitSuffix(basis: LineUnitPriceBasis | undefined): string {
    return basis === 'linear' ? 'م' : 'م²';
}

/**
 * A single piece's units from the line's dimensions — zero without dimensions.
 *
 * Square multiplies two dimensions, and linear measures one, saved in widthCm alone (Task 80). A
 * line without a basis is measured by its two dimensions as before — it is a square line by virtue
 * of carrying two dimensions.
 */
export function lineAreaSqm(line: { widthCm?: number | null; heightCm?: number | null; unitPriceBasis?: LineUnitPriceBasis }): number {
    if (line.widthCm == null) return 0;

    const raw = line.unitPriceBasis === 'linear' ? line.widthCm / 100 : line.heightCm == null ? 0 : (line.widthCm / 100) * (line.heightCm / 100);

    return Math.round((raw + Number.EPSILON) * 100) / 100;
}

/**
 * The line's price as read: a service line priced by dimensions carries the measuring unit's price,
 * not the piece's, so its unit is appended lest it be read as the piece's price while the total is
 * lower or higher. Other lines — and lines saved before this change — are shown as they were.
 */
export function formatLineUnitPrice(line: { unitPrice: number; unitPriceBasis?: LineUnitPriceBasis }): string {
    return line.unitPriceBasis ? `${formatCurrency(line.unitPrice)}/${unitSuffix(line.unitPriceBasis)}` : formatCurrency(line.unitPrice);
}

/**
 * The line's dimensions description for printing and display: "100×50 cm (0.5 m²)" for square and
 * "200 cm (2 m)" for linear, with the piece count mentioned for a line of a product priced by the
 * meter — since its quantity is a total area. Returns null without dimensions.
 */
export function formatLineSize(line: {
    widthCm?: number | null;
    heightCm?: number | null;
    pieces?: number | null;
    unitPriceBasis?: LineUnitPriceBasis;
}): string | null {
    if (line.widthCm == null) return null;
    if (line.unitPriceBasis !== 'linear' && line.heightCm == null) return null;

    const measure = lineAreaSqm(line);
    const size =
        line.unitPriceBasis === 'linear'
            ? `${line.widthCm} سم (${measure} م)`
            : `${line.widthCm}×${line.heightCm} سم (${measure} م²)`;

    return line.pieces != null && line.pieces > 1 ? `${size} × ${line.pieces} قطعة` : size;
}

/** The status badge colors — a single source for the invoice list and its view screen. */
/**
 * Task 241 — a price tier by quantity, as stored on the service and the product. A null "to" =
 * "more than". A tier starts right after the previous "to", and no "from" is stored.
 */
export type PriceTier = {
    to: number | null;
    price: number;
    min_price: number | null;
    max_price: number | null;
};

/**
 * The tier the quantity falls in: the first "to" ≥ the quantity, and anything above the last takes
 * the last. The counterpart of PriceTiers::tierFor().
 */
export function tierFor(tiers: PriceTier[] | null | undefined, quantity: number): PriceTier | null {
    if (!tiers?.length) return null;
    return tiers.find((t) => t.to === null || quantity <= t.to) ?? tiers[tiers.length - 1];
}

/**
 * "Up to 10" / "more than 10 up to 20" / "more than 20" — "from" is computed from the previous
 * "to".
 */
export function tierRangeLabel(tiers: PriceTier[], index: number): string {
    const from = index > 0 ? tiers[index - 1].to : null;
    const to = tiers[index].to;
    if (from === null) return to === null ? 'كل الكميات' : `حتى ${to}`;
    return to === null ? `أكثر من ${from}` : `أكثر من ${from} حتى ${to}`;
}

export const INVOICE_STATUS_COLORS: Record<string, string> = {
    paid: 'border-green-200 bg-green-50 text-green-700',
    partially_paid: 'border-amber-200 bg-amber-50 text-amber-700 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-300',
    due: 'border-red-200 bg-red-50 text-red-700',
    cancelled: 'border-border bg-muted/60 text-muted-foreground',
    returned: 'border-red-300 bg-red-100 text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-300',
};

/**
 * The only derivation of the printed document's nature: a due invoice on which nothing was received
 * is not a tax document, so it prints as a quotation. A deposit, however, counts as settlement —
 * once a payment is received the invoice becomes a tax invoice (B2B) if the customer has a tax
 * number, otherwise a simplified tax invoice (B2C), for the invoice's full value, not the amount
 * received.
 *
 * Used by every print page and the invoice view screen — do not repeat the condition anywhere else.
 * Its counterpart on the server is InvoiceStatusEnum::isTaxDocument().
 */
export function invoiceDocument(invoice: DocumentSource): InvoiceDocument {
    // A returned one is an invoice that was approved and then returned — neither a quotation nor a
    // tax document in force.
    if (invoice.status === 'returned') {
        return { title: 'فاتورة مرتجعة', isQuotation: false, disclaimer: null };
    }

    // An independent quotation (the quotations table) — not an invoice in any case.
    if (invoice.status === 'quotation') {
        return { title: 'عرض سعر', isQuotation: true, disclaimer: QUOTATION_DISCLAIMER };
    }

    // An invoice on which nothing was received: the accountant has not approved it yet, so it
    // carries no tax elements.
    if (invoice.status !== 'paid' && invoice.status !== 'partially_paid') {
        return { title: 'لم يتم التعميد', isQuotation: true, disclaimer: UNAPPROVED_DISCLAIMER };
    }

    return {
        // Temporary until the e-invoicing (ZATCA) integration: one title for both cases. After the
        // integration it goes back to: customerTaxNumber ? "tax invoice" : "simplified tax
        // invoice".
        title: 'تعميد واتفاقية عمل',
        isQuotation: false,
        disclaimer: null,
    };
}

export function invoiceDocumentTitle(invoice: DocumentSource): string {
    return invoiceDocument(invoice).title;
}

/** The notice printed at the bottom of a quotation. */
export const QUOTATION_DISCLAIMER = 'هذا العرض غير ملزم ولا يُعد فاتورة ضريبية';

/** The notice printed on an invoice on which nothing has been received yet. */
export const UNAPPROVED_DISCLAIMER = 'لا تُعد فاتورة ضريبية قبل السداد';

export interface TotalsBreakdownInput {
    /** The VAT rate applied to this invoice */
    vatPct: number;
    /** The VAT amount as computed by the server (or the POS preview) */
    vatAmount: number;
    /** The total the customer pays — including VAT */
    totalAmount: number;
    /** The discounts as actually taken off the customer's invoice (including VAT), in display order */
    discounts: number[];
    /**
     * The delivery fee including VAT (Task 93) — zero or absent on every invoice without shipping.
     * Passed so it is subtracted from the subtotal: otherwise the subtotal swallows it, since it is
     * derived backwards from the total, making the services sale look more expensive than it was.
     */
    shippingFee?: number;
}

export interface TotalsBreakdown {
    /** The subtotal net of VAT, before the invoice's discounts */
    subtotal: number;
    /** The same discounts net of VAT, in the input's order */
    discounts: number[];
    /** The delivery fee net of VAT — a separate line added above the total */
    shipping: number;
    vatAmount: number;
    /** The total including VAT = what the customer pays */
    total: number;
}

const round2 = (value: number): number => Math.round(value * 100) / 100;

/**
 * The only derivation of the "subtotal / VAT / total" display on every screen that shows or
 * previews an invoice. The prices entered in the POS include VAT, so the total is what the customer
 * pays and VAT is extracted from within it — hence the subtotal is shown net of VAT, and the
 * discounts are shown net of it too, so the column adds up to the cent:
 *
 *   subtotal − discounts + VAT = total
 *
 * The subtotal is derived from (total − VAT) plus the net discounts, not from the sum of the lines,
 * so rounding does not produce a one-cent difference in the column.
 */
export function invoiceTotals({ vatPct, vatAmount, totalAmount, discounts, shippingFee = 0 }: TotalsBreakdownInput): TotalsBreakdown {
    const netDiscounts = discounts.map((discount) => round2(discount / (1 + vatPct / 100)));
    // Task 93: the shipping share leaves the net before the subtotal is derived — shipping is the
    // sale of a transport service, not of the center's services, so it is shown as a separate line
    // above the total:
    //
    //   subtotal − discounts + delivery + VAT = total
    const netShipping = round2(shippingFee / (1 + vatPct / 100));
    const net = round2(totalAmount - vatAmount - netShipping);

    return {
        subtotal: round2(net + netDiscounts.reduce((sum, discount) => sum + discount, 0)),
        discounts: netDiscounts,
        shipping: netShipping,
        vatAmount,
        total: totalAmount,
    };
}
