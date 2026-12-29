export type CustomerType = 'individual' | 'corporate';
export type CustomerTier = 'none' | 'bronze' | 'silver' | 'gold';

export interface Customer {
    id: number;
    fullName: string;
    phone: string;
    email: string | null;
    /**
     * The branch of their account when it is a single account (the user's branch, or their only
     * branch).
     */
    branchId: number | null;
    /** Super-admin only — the customer's branch names, omitted for branch-scoped roles. */
    branchName?: string | null;
    /** Super-admin only — the customer's account in each branch. */
    branches?: CustomerBranchAccount[];
    customerType: {
        value: CustomerType;
        label: string;
    };
    companyName: string | null;
    taxNumber: string | null;
    creditLimit: number | null;
    agentId: number | null;
    agent?: { id: number; name: string } | null;
    pointsBalance: number;
    cumulativeSpend: number;
    tier: {
        value: CustomerTier;
        label: string;
    };
    notes: string | null;
    isActive: boolean;
    /** An employee does not edit a corporate customer (CustomerPolicy::update) */
    canEdit: boolean;
    createdAt: string;
    updatedAt: string;
}

/** The customer's account in one branch (customer_branch). */
export interface CustomerBranchAccount {
    branchId: number;
    branchName: string | null;
    pointsBalance: number;
    cumulativeSpend: number;
    tier: { value: CustomerTier; label: string };
    creditLimit: number | null;
    isActive: boolean;
}

export interface PaginatedCustomer {
    data: Customer[];
    links: Record<string, string | null>;
    meta: Record<string, unknown>;
}

export interface CustomerPageStats {
    [customerId: number]: {
        invoiceCount: number;
        outstanding: number;
        lastVisit: string | null;
    };
}

export interface CustomerFinancialSummary {
    invoiceCount: number;
    totalBilled: number;
    totalPaid: number;
    totalOutstanding: number;
    creditLimit: number | null;
    availableCredit: number | null;
}

export interface LoyaltyTransaction {
    id: number;
    type: 'earn' | 'redeem' | 'manual_adjust' | 'expire';
    points: number;
    balance_after: number;
    notes: string | null;
    created_at: string;
}

export interface InvoiceHistoryItem {
    id: number;
    invoice_number: string;
    total_amount: number;
    status: 'paid' | 'due' | 'cancelled';
    created_at: string;
    type: 'service' | 'product';
}

export interface TimelineAuditEvent {
    id: string;
    kind: 'audit';
    event: 'created' | 'updated' | 'deleted' | string;
    causer: string | null;
    changedFields: string[];
    occurredAt: string;
}

export interface TimelineInvoiceEvent {
    id: string;
    kind: 'invoice';
    invoiceId: number;
    invoiceType: 'service' | 'product';
    invoiceNumber: string;
    amount: number;
    status: 'paid' | 'due' | 'cancelled';
    occurredAt: string;
}

export interface TimelineLoyaltyEvent {
    id: string;
    kind: 'loyalty';
    loyaltyType: 'earn' | 'redeem' | 'manual_adjust' | 'expire';
    points: number;
    balanceAfter: number;
    notes: string | null;
    occurredAt: string;
}

export interface TimelineRefundEvent {
    id: string;
    kind: 'refund';
    amount: number;
    reason: string;
    occurredAt: string;
}

export type CustomerTimelineEvent =
    | TimelineAuditEvent
    | TimelineInvoiceEvent
    | TimelineLoyaltyEvent
    | TimelineRefundEvent;

export interface CustomerMonthlySpendPoint {
    month: string;
    service: number;
    product: number;
}

export interface CustomerAnalyticsKpis {
    paidInvoiceCount: number;
    lifetimeSpend: number;
    avgInvoiceValue: number;
    purchasesPerMonth: number;
    firstPurchaseAt: string | null;
    lastPurchaseAt: string | null;
    daysSinceLastPurchase: number | null;
}

export interface CustomerTopItem {
    name: string;
    qty: number;
    total: number;
}

export interface CustomerAnalytics {
    monthlySpend: CustomerMonthlySpendPoint[];
    kpis: CustomerAnalyticsKpis;
    topServices: CustomerTopItem[];
    topProducts: CustomerTopItem[];
}

export interface OutstandingReportItem {
    id: number;
    fullName: string;
    phone: string;
    companyName: string | null;
    totalDue: number;
    oldestDue: string;
}
