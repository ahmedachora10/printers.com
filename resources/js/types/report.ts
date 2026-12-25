export interface CommissionReportSummaryRow {
    userId: number;
    userName: string;
    lineCount: number;
    /**
     * Task 174: the total of the approved invoices the employee created — including VAT, minus
     * refunds.
     */
    revenue: number;
    /** The payments of those invoices, by the day they were received. */
    collected: number;
    earned: number;
    /** Client answers (question 5): earned split up — products + services = earned */
    productEarned: number;
    serviceEarned: number;
    paid: number;
    pending: number;
    /** Agent line-commissions on the approved invoices this employee raised. */
    lineCommission: number;
    /** The materials cost deducted from the commission base on those invoices — internal. */
    materials: number;
}

/** One calendar day of the filtered range — quiet days are present and read zero. */
export interface CommissionReportDayRow {
    date: string;
    lineCount: number;
    earned: number;
    paid: number;
    pending: number;
    lineCommission: number;
    materials: number;
    /**
     * Task 133: invoices approved on the day of the first payment — including VAT, minus the day's
     * refunds.
     */
    invoiceCount: number;
    revenue: number;
    /** What was collected in the day, with its VAT in `vat`. */
    collected: number;
    vat: number;
    /** revenue − materials − lineCommission (the employee's commission is not subtracted). */
    afterMaterials: number;
}

export interface CommissionReportLine {
    id: number;
    userId: number;
    userName: string;
    invoiceId: number;
    invoiceNumber: string;
    /** Task 175: the invoice total — it repeats on all its items, so it is not summed. */
    invoiceTotal: number;
    /**
     * What was collected on the invoice so far — it repeats like `invoiceTotal`, so it is not
     * summed.
     */
    invoiceCollected: number;
    invoiceStatus: 'paid' | 'due' | 'cancelled' | 'returned';
    serviceName: string;
    isProduct: boolean;
    amount: number;
    /** The agent's share of this same line — shown beside `amount`, never added to it. */
    lineCommission: number;
    /** This line's materials cost — already deducted from `amount`, shown for clarification. */
    materials: number;
    tierApplied: number | null;
    sourceType: string;
    sourceLabel: string;
    earnedAt: string | null;
    paidAt: string | null;
}

export interface CommissionReportTotals {
    earned: number;
    productEarned: number;
    serviceEarned: number;
    paid: number;
    pending: number;
    lineCommission: number;
    materials: number;
    lineCount: number;
    revenue: number;
    collected: number;
    vat: number;
    invoiceCount: number;
    afterMaterials: number;
    /** afterMaterials − employee commission: the total revenue card. */
    netRevenue: number;
}

export interface CommissionReportFilters {
    from: string | null;
    to: string | null;
    employee: string | null;
    branch: string | null;
    status: 'all' | 'paid' | 'pending';
}

/**
 * The incentives and deductions report — a row per employee: what was targeted of them, what was
 * paid to them and what was deducted from them.
 */
export interface IncentiveReportSummaryRow {
    userId: number;
    userName: string | null;
    branchName: string | null;
    planCount: number;
    target: number;
    achieved: number;
    progressPct: number;
    /** The bonuses of plans that reached their target — due or paid. */
    bonusEarned: number;
    bonusPaid: number;
    deductions: number;
    deductionCount: number;
    /** Paid minus deductions — a reading, not an entry. */
    net: number;
}

export interface IncentiveReportPlanRow {
    id: number;
    userId: number;
    userName: string | null;
    branchName: string | null;
    periodLabel: string;
    target: number;
    achieved: number;
    progressPct: number;
    /** "2 of 3" — null before reaching the lowest tier (Task 105). */
    reachedTier: string | null;
    bonusAmount: number;
    bonusPaid: number;
    status: string;
    statusLabel: string;
}

export interface IncentiveReportDeductionRow {
    id: number;
    userId: number;
    userName: string | null;
    branchName: string | null;
    amount: number;
    reasonLabel: string;
    reasonText: string;
    deductedBy: string | null;
    deductedAt: string | null;
    notes: string | null;
}

export interface IncentiveReportReasonRow {
    reason: string;
    reasonLabel: string;
    count: number;
    amount: number;
}

export interface IncentiveReportTotals {
    employeeCount: number;
    planCount: number;
    target: number;
    achieved: number;
    progressPct: number;
    bonusEarned: number;
    bonusPaid: number;
    deductions: number;
    deductionCount: number;
    net: number;
}

export interface IncentiveReportFilters {
    from: string | null;
    to: string | null;
    branch: string | null;
    employee: string | null;
    status: string | null;
}
