export type ExpenseSource = 'cash_drawer' | 'company_transfer';

export interface ExpenseAttachment {
    id: number;
    name: string;
    url: string;
}

/** Task 187 — a bank account option; filtered by the expense's branch like categories. */
export interface BankAccountOption {
    id: number;
    name: string;
    branchId: number;
}

export interface Expense {
    id: number;
    branchId: number;
    /**
     * Task 259: null on an employee's request not accepted yet — the accountant chooses it on
     * acceptance.
     */
    expenseCategoryId: number | null;
    categoryName: string | null;
    qty: number;
    unitPrice: number;
    total: number;
    /** Task 110 — only cash is subtracted from the remaining cash */
    paidFrom: ExpenseSource;
    /** Task 187 — the transfer's account; null for cash and for old transfers */
    bankAccountId: number | null;
    bankAccountName: string | null;
    supplierName: string | null;
    /**
     * Task 198 — non-null = a delivery settlement expense: the driver changes and the invoice link
     * is fixed
     */
    deliveryProviderId: number | null;
    receiptReference: string | null;
    comment: string | null;
    /**
     * Task 112/187 — attachments through an authorized route, and the linked invoices with each
     * one's share
     */
    attachments: ExpenseAttachment[];
    invoices: { id: number; invoiceNumber: string; amount: number }[];
    date: string;
    dateLabel: string;
    userName: string | null;
    createdAt: string;
    /** Task 113 — null = not approved */
    approvedAt: string | null;
    approvedByName: string | null;
    /**
     * Task 157 — an employee request; pendingRequest = the accountant has not accepted it yet, so
     * it is not counted.
     */
    requestedByName: string | null;
    pendingRequest: boolean;
    canAccept: boolean;
    canApprove: boolean;
    canUnapprove: boolean;
    canUpdate: boolean;
    canDelete: boolean;
    /** Post-approval edits, newest first */
    history: { id: number; byName: string | null; at: string; old: Record<string, unknown>; new: Record<string, unknown> }[];
}

export interface PaginatedExpense {
    data: Expense[];
    links: Record<string, string | null>;
    meta: Record<string, unknown>;
}
