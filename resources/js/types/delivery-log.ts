/**
 * Task 93 — today's deliveries statement. Task 111: and settling the driver's wage for each
 * delivery.
 */

/** Task 170 — a row is a delivery: `id` is the delivery's, and `invoiceId` its invoice's. */
export interface DeliveryLogRow {
    id: number;
    invoiceId: number;
    invoiceNumber: string;
    createdAt: string | null;
    /** The employee who issued the invoice */
    employeeName: string | null;
    customerName: string | null;
    customerPhone: string | null;
    /** The address snapshot at invoicing time */
    address: string | null;
    zoneName: string | null;
    providerId: number | null;
    providerName: string | null;
    providerPhone: string | null;
    shippingFee: number;
    branchName: string | null;
    statusLabel: string;
    branchId: number;
    /** Task 111 — null = not settled. Independent of statusLabel (the customer's settlement). */
    settlement: {
        expenseId: number;
        amount: number;
        paidFromLabel: string;
        settledByName: string | null;
        settledAt: string | null;
    } | null;
    /** Task 193 — no settlement before the invoice is fully settled. */
    invoicePaid: boolean;
}

/** A row per driver over the whole range — not over the displayed page. */
export interface DeliveryLogProviderRow {
    providerId: number;
    providerName: string | null;
    providerPhone: string | null;
    deliveries: number;
    fees: number;
}

export interface DeliveryLogTotals {
    deliveries: number;
    fees: number;
    providers: number;
}

export interface DeliveryLogFilters {
    from: string | null;
    to: string | null;
    branch: string | null;
    provider: string | null;
}
