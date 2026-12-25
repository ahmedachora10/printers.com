import { type ReceiptFile } from '@/components/invoices/receipt-field';
export type RefundSourceType = 'product' | 'service';

export interface RefundListItem {
    id: number;
    sourceType: RefundSourceType;
    sourceTypeLabel: string;
    invoiceId: number | null;
    invoiceNumber: string | null;
    amount: number;
    reason: string;
    stockReversed: boolean;
    /** Task 131 — null for refunds from before the field */
    paymentMethodName: string | null;
    receipts: ReceiptFile[];
    userName: string | null;
    createdAt: string | null;
}

export interface PaginatedRefund {
    data: RefundListItem[];
    links: Record<string, string | null>;
    meta: Record<string, unknown>;
}

export interface RefundFilters {
    source_type?: string;
    date_from?: string;
    date_to?: string;
}

export interface InvoiceLookupResult {
    id: number;
    number: string;
    type: RefundSourceType;
    typeLabel: string;
    status: string;
    totalAmount: number;
    /** What was actually collected on the invoice — it is the cap on what is refunded, not the total */
    collectedAmount: number;
    alreadyRefunded: number;
    refundable: number;
    customerName: string | null;
    hasProducts: boolean;
    /**
     * A service invoice whose materials were actually deducted from stock — that is, it was
     * approved
     */
    hasMaterials: boolean;
    stockReversed: boolean;
    /** The invoice branch's methods — for choosing how the amount is refunded (Task 131) */
    paymentMethods: { id: number; name: string; requiresAttachment?: boolean }[];
}
