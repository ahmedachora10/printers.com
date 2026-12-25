import { invoiceTotals } from '@/lib/invoice';
import { formatCurrency } from '@/lib/utils';

/**
 * The minimum the total breakdown needs — covers the saved invoice and the POS invoice alike, since
 * both carry the same four discount columns.
 */
export interface PrintTotalsSource {
    tierDiscountAmount: number;
    couponDiscount: number;
    agentDiscount: number;
    pointsDiscount: number;
    /** An extra discount after the sale (at collection) — ApplyInvoiceDiscountAction. */
    manualDiscount: number;
    vatPct: number;
    vatAmount: number;
    totalAmount: number;
    /**
     * The delivery fee including VAT (Task 93) — absent or zero on product invoices and on every
     * service invoice without shipping, so no line shows for it.
     */
    shippingFee?: number | null;
}

/** The discount labels, in the order of the invoiceTotals array. */
const DISCOUNT_LABELS = ['خصم الفئة', 'خصم الكوبون', 'خصم المندوب', 'استبدال النقاط', 'خصم إضافي'];

/**
 * The total breakdown shown on any sheet: it relies on the figures stored on the invoice
 * (vat_amount and total_amount), not a recomputation from the sum of the lines, so what is printed
 * agrees with the view screen and the tax QR code.
 */
export function printTotals(invoice: PrintTotalsSource) {
    return invoiceTotals({
        vatPct: invoice.vatPct,
        vatAmount: invoice.vatAmount,
        totalAmount: invoice.totalAmount,
        shippingFee: invoice.shippingFee ?? 0,
        discounts: [invoice.tierDiscountAmount, invoice.couponDiscount, invoice.agentDiscount, invoice.pointsDiscount, invoice.manualDiscount],
    });
}

/**
 * The "subtotal / discounts / VAT / total" block on the thermal receipt — a single source for the
 * invoice print page and the two POS receipts.
 */
export function ThermalTotals({ invoice }: { invoice: PrintTotalsSource }) {
    const totals = printTotals(invoice);

    return (
        <>
            <div className="flex justify-between">
                <span>المجموع الفرعي</span>
                <span>{formatCurrency(totals.subtotal)}</span>
            </div>
            {totals.discounts.map((discount, i) =>
                discount > 0 ? (
                    <div key={i} className="flex justify-between">
                        <span>{DISCOUNT_LABELS[i]}</span>
                        <span>−{formatCurrency(discount)}</span>
                    </div>
                ) : null,
            )}
            {/* Task 93: delivery is a clear separate line — an addition, not a discount. It shows
                even at zero whenever there is shipping, so the customer reads that delivery was
                free. */}
            {invoice.shippingFee !== undefined && invoice.shippingFee !== null && (
                <div className="flex justify-between">
                    <span>التوصيل</span>
                    <span>{invoice.shippingFee > 0 ? formatCurrency(totals.shipping) : 'مجاني'}</span>
                </div>
            )}
            <div className="flex justify-between">
                <span>الضريبة ({invoice.vatPct}%)</span>
                <span>{formatCurrency(totals.vatAmount)}</span>
            </div>
            <div className="mt-1 flex justify-between border-t border-black pt-1 text-sm font-bold">
                <span>الإجمالي</span>
                <span>{formatCurrency(totals.total)}</span>
            </div>
        </>
    );
}
