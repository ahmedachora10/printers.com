export interface SalesReportTotals {
    invoiceCount: number;
    subtotal: number;
    discounts: number;
    vat: number;
    /** The total of delivery fees — inside the total and shown separately (Task 93) */
    shipping: number;
    /** The total refunded to customers, positive — and `total` is net of it */
    refunds: number;
    total: number;
    /** What was collected by cash methods (is_cash) — net of cash refunds (Task 97) */
    cash: number;
    /**
     * The range's expenses from the expenses table alone — not including the value of incoming
     * stock (Task 87)
     */
    expenses: number;
    /** What was paid of it from the cashier's drawer — bank transfers are outside it (Task 110) */
    cashExpenses: number;
    /** cash − cashExpenses: the cash expected in the drawer (Tasks 97 and 110) */
    cashRemaining: number;
    /** total − expenses: the total minus all expenses (Task 120) */
    net: number;
    /** expenses − cashExpenses: what was paid by bank transfer (Task 119) */
    transferExpenses: number;
    /** total − cashExpenses (Task 119) */
    totalAfterCashExpenses: number;
    /** total − transferExpenses (Task 119) */
    totalAfterTransferExpenses: number;
}

export interface SalesReportTypeRow {
    type: 'product' | 'service';
    label: string;
    count: number;
    subtotal: number;
    discounts: number;
    vat: number;
    /** The total of delivery fees — inside the total and shown separately (Task 93) */
    shipping: number;
    refunds: number;
    total: number;
}

export interface SalesReportDayRow {
    date: string;
    count: number;
    total: number;
    /** What was collected in cash in the day (Task 97) */
    cash: number;
    /** The day's expenses from the expenses table alone (Task 87) */
    expenses: number;
    /**
     * cash − what was paid from the cashier's drawer (Task 110) — may be negative on a day with a
     * cash expense and no cash collection
     */
    cashRemaining: number;
    /** total − expenses (Task 120) */
    net: number;
}

export interface SalesReportEmployeeRow {
    userId: number;
    userName: string;
    count: number;
    total: number;
}

export interface SalesReportPaymentMethodRow {
    methodId: number | null;
    methodName: string;
    /** A cash method — expenses are subtracted from it (Task 97) */
    isCash: boolean;
    count: number;
    /** Net of refunds — and the total before them is total + refunds (Task 176) */
    total: number;
    /** Task 131: what was refunded by this method, positive */
    refunds: number;
    /** Task 234: transfer expenses from the bank accounts linked to this method */
    transferExpenses: number;
}

/** Task 178 — a collection event (a payment or a refund) under its payment method. */
export interface SalesReportMethodInvoice {
    invoiceId: number;
    invoiceType: 'product' | 'service';
    invoiceNumber: string;
    invoiceCreatedAt: string;
    /** 0 = "unspecified" */
    methodId: number;
    kind: 'تحصيل' | 'مرتجع';
    userName: string;
    /** Negative for a refund */
    total: number;
    paidAt: string | null;
}

export interface SalesReportBranchRow {
    branchId: number;
    branchName: string;
    count: number;
    total: number;
}

export interface SalesReportFilters {
    from: string | null;
    to: string | null;
    branch: string | null;
    type: 'all' | 'product' | 'service';
}

/**
 * Task 122 — the network balancing file for the report's day and branch (null when the report
 * covers more than one day or branch).
 */
export interface SalesReportSettlement {
    branchId: number;
    date: string;
    file: { name: string; uploadedAt: string; url: string } | null;
}
