/** The expenses report (Task 32) — matches ExpenseReportController. */

export interface ExpenseReportTotals {
    expenseCount: number;
    total: number;
    /** What was paid from the cashier's drawer (Task 110) */
    cashTotal: number;
    /**
     * Task 123 — the unapproved: counted in the total above, and labelled because it is still
     * editable.
     */
    pendingCount: number;
    pendingTotal: number;
    average: number;
    topCategoryName: string | null;
    topCategoryTotal: number;
}

export interface ExpenseReportCategoryRow {
    categoryId: number | null;
    name: string;
    count: number;
    total: number;
    /** The category's share of total expenses, in percent. */
    pct: number;
}

export interface ExpenseReportDayRow {
    date: string;
    count: number;
    total: number;
}

export interface ExpenseReportRow {
    id: number;
    date: string;
    categoryName: string;
    branchName: string | null;
    supplierName: string | null;
    qty: number;
    unitPrice: number;
    total: number;
    paidFromLabel: string;
    /** Task 187 — null for cash and for old transfers */
    bankAccountName: string | null;
    receiptReference: string | null;
    userName: string | null;
}

export interface ExpenseReportFilters {
    from?: string | null;
    to?: string | null;
    branch?: string | null;
    category?: string | null;
    bank_account?: string | null;
}
