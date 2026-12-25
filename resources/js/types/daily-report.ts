export interface DailyReportRow {
    date: string;
    /** Set only in detailed mode (two or more employees selected). */
    employeeId: number | null;
    employeeName: string | null;
    /** Closing row summing the day's employee rows. */
    isTotal: boolean;
    products: number;
    services: number;
    /** The total of delivery fees — outside "services" and inside "total" (Task 93) */
    shipping: number;
    total: number;
    /**
     * What was actually collected in the day from invoice payments, in full before refunds (Task
     * 181).
     */
    collected: number;
    /** What was refunded to customers in the day — subtracted in remaining, not from collected. */
    refunds: number;
    commission: number;
    purchases: number;
    remaining: number;
    /** Remaining − the employees' commission (Task 181). */
    afterCommission: number;
    vat: number;
}

export interface DailyReportTotals {
    dayCount: number;
    products: number;
    services: number;
    /** The total of delivery fees — outside "services" and inside "total" (Task 93) */
    shipping: number;
    total: number;
    collected: number;
    refunds: number;
    commission: number;
    purchases: number;
    remaining: number;
    afterCommission: number;
    vat: number;
}

export interface DailyReportFilters {
    from: string | null;
    to: string | null;
    branch: string | null;
    /** Comma-separated employee ids, e.g. "3,7". */
    employee: string | null;
}
