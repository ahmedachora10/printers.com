import { type ReceiptFile } from '@/components/invoices/receipt-field';
import { type DeliveryLogRow } from './delivery-log';
import { type ReturnRequestItem } from './return-request';

export type InvoiceType = 'product' | 'service';
export type InvoiceStatus = 'paid' | 'partially_paid' | 'due' | 'cancelled' | 'returned';
/** The delivery date's status relative to today — computed on the server (DeliveryStatusEnum). */
export type DeliveryStatus = 'delivered' | 'overdue' | 'today' | 'upcoming';

export interface InvoiceLine {
    name: string;
    /** Free-text detail typed at the POS; service lines only. */
    notes: string | null;
    sku: string | null;
    /** The billed quantity — an area in square meters for a line priced by area */
    qty: number;
    unitPrice: number;
    /**
     * What the price above measures: 'sqm' a square meter price, 'linear' a linear meter price, and
     * null a unit/piece price
     */
    unitPriceBasis?: 'sqm' | 'linear' | null;
    widthCm: number | null;
    heightCm: number | null;
    /**
     * The piece count of a line of a product priced by the meter — the quantity above is its total
     * area
     */
    pieces: number | null;
    discountPct: number;
    subtotal: number;
    /**
     * The employee's commission on this line — an internal figure, null for whoever may not see it
     * and for every printed sheet
     */
    commissionAmount: number | null;
    /** The material cost per unit and its total × quantity — internal too (Task 94), services only */
    materialsCost: number | null;
    materialsTotal: number | null;
    /** The commission tier applied to the line (M15) */
    tierApplied: number | null;
    /** Task 251: the line's commission owners, each with their commission */
    lineAgents: { name: string | null; amount: number }[];
}

export interface InvoiceBranch {
    name: string | null;
    phone: string | null;
    address: string | null;
    commercialRegNo: string | null;
    taxNumber: string | null;
    logoUrl: string | null;
}

export interface InvoiceRefund {
    id: number;
    amount: number;
    reason: string;
    stockReversed: boolean;
    paymentMethodName: string | null;
    userName: string | null;
    createdAt: string | null;
    /** Editing or undoing it — the super admin and the branch manager */
    canRevise: boolean;
    paymentMethodId: number | null;
    /** Task 301: the transfer proof and the reasons of past edits — for whoever may view refunds */
    receipts: ReceiptFile[];
    revisions: { reason: string | null; userName: string | null; createdAt: string | null }[];
}

/** A single payment on the invoice — a deposit or a later payment. */
export interface InvoicePayment {
    id: number;
    amount: number;
    paidAt: string | null;
    paymentMethod: string | null;
    paymentMethodId: number | null;
    recordedByName: string | null;
    notes: string | null;
    /** This payment's receipts with their protected links (Task 229) */
    receipts: ReceiptFile[];
}

/** A single change of the payment method — on the invoice or on one of its payments (Task 99). */
export interface PaymentMethodChange {
    id: number;
    old: string | null;
    new: string | null;
    isPayment: boolean;
    byName: string | null;
    at: string | null;
}

/**
 * A message in a service invoice's internal thread (Task 100) — it reaches no sheet for the
 * customer.
 */
export interface InvoiceMessage {
    id: number;
    /** null = the migrated Task 95 note */
    authorId: number | null;
    authorName: string;
    authorRole: string | null;
    /** null for a deleted one — it stays in the thread without its text */
    body: string | null;
    /** Task 208 — the name of whoever the private message was sent to, null = everyone */
    privateTo: string | null;
    createdAt: string | null;
    /** New to this viewer since their last visit */
    isNew: boolean;
    /** Read by someone other than its sender */
    isRead: boolean;
    actionedAt: string | null;
    actionedByName: string | null;
    editedAt: string | null;
    deletedAt: string | null;
    deletedByName: string | null;
    attachments: { id: number; name: string; url: string; isImage: boolean }[];
    canMarkActioned: boolean;
}

/** Task 209 — a row in the notes list alone. */
/** Task 223 — one row per invoice: its last message and their count. */
export interface InvoiceMessageRow {
    invoiceId: number;
    invoiceNumber: string | null;
    authorName: string;
    body: string | null;
    /** The name of whoever the private one was sent to, null = everyone */
    privateTo: string | null;
    createdAt: string | null;
    messageCount: number;
    unreadCount: number;
    /** Task 221 */
    closedAt: string | null;
    canClose: boolean;
}

export interface InvoiceThread {
    messages: InvoiceMessage[];
    closedAt: string | null;
    closedByName: string | null;
    canPost: boolean;
    canModerate: boolean;
    /** `role:accountant` / `role:branch-admin` / `user:{id}` */
    mentionables: { token: string; label: string }[];
}

export interface InvoiceAgent {
    name: string | null;
    mode: 'discount' | 'rebate';
    rebate: number;
    lineCommission: number;
    discount: number;
    isRebatePaid: boolean;
}

export interface Invoice {
    id: number;
    type: InvoiceType;
    typeLabel: string;
    invoiceNumber: string;
    createdAt: string | null;
    paidAt: string | null;
    status: InvoiceStatus;
    statusLabel: string;
    /**
     * An internal note — product invoices alone; services became a thread (Task 100). null for
     * whoever may not see it and for every printed sheet
     */
    internalNotes: string | null;
    /**
     * Task 112 — the linked expenses; empty in print and for whoever does not manage them, except
     * the employee owning the invoice (Task 254)
     */
    linkedExpenses: {
        id: number;
        categoryName: string | null;
        total: number;
        /** Task 187 — this invoice's share of the expense (= total when there is no split) */
        amount: number;
        date: string;
        paidFromLabel: string;
        attachments: { id: number; name: string; url: string }[];
        /**
         * Task 157 — an employee request the accountant has not accepted: shown and not part of the
         * total.
         */
        pendingRequest: boolean;
        /** Task 224 */
        canApprove: boolean;
        /** Task 256 */
        canUnapprove: boolean;
    }[];
    canEditInternalNotes: boolean;
    /** Why a reviewer rejected the invoice — service invoices only. */
    cancellationReason: string | null;
    cancelledByName: string | null;
    cancelledAt: string | null;
    /** Task 225 — the return reason (service invoices). */
    returnReason: string | null;
    /** The date the work is due to the customer — service invoices only */
    deliveryAt: string | null;
    deliveryStatus: DeliveryStatus | null;
    /** The actual work delivery stamp and who delivered it (Task 31) */
    deliveredAt: string | null;
    deliveredByName: string | null;
    canDeliver: boolean;
    subtotal: number;
    tierDiscountPct: number;
    tierDiscountAmount: number;
    couponDiscount: number;
    agentDiscount: number;
    agents: InvoiceAgent[];
    pointsRedeemed: number;
    pointsDiscount: number;
    /** An extra discount after the sale (at collection) — ApplyInvoiceDiscountAction. */
    manualDiscount: number;
    vatPct: number;
    vatAmount: number;
    totalAmount: number;
    /**
     * Task 93 — delivery. null on product invoices and on a service invoice without delivery (Task
     * 109).
     */
    shippingFee: number | null;
    /** The deliveries' driver names joined with an Arabic comma for the delivery line in the totals. */
    shippingProviderName: string | null;
    /** Tasks 109, 170 — the deliveries for the details card; empty where shippingFee is null. */
    shipments: {
        id: number;
        providerName: string | null;
        providerPhone: string | null;
        zoneName: string | null;
        distanceKm: number | null;
        address: string | null;
        fee: number;
        /** Task 190 — the driver's wage settlement; it reaches only whoever settles (settleForm) */
        settlement: DeliveryLogRow['settlement'];
    }[];
    /**
     * A delivery requested after the invoice was approved and not approved by the accountant yet —
     * outside the total.
     */
    pendingShipments: {
        id: number;
        providerName: string | null;
        zoneName: string | null;
        address: string | null;
        fee: number;
        requestedByName: string | null;
        requestedAt: string | null;
    }[];
    canRequestShipment: boolean;
    canApproveShipment: boolean;
    employeeCommission: number | null;
    /** The helpers on a service invoice — each one's commission on their share */
    helpers: {
        name: string | null;
        serviceName: string;
        /**
         * Their share: a percentage of the invoice's net or a fixed amount including VAT; shareNet
         * is their commission base.
         */
        shareType: 'amount' | 'percentage';
        shareValue: number;
        shareNet: number;
        /** null for anyone but the helper themselves and the two managers */
        commissionPct: number | null;
        commission: number | null;
    }[];
    /** The employee owning the invoice — whoever created it, not whoever prints it */
    userName: string | null;
    customerName: string | null;
    customerPhone: string | null;
    customerTaxNumber: string | null;
    /**
     * The payment method as read: the payments' methods if settled by payments, otherwise the
     * invoice's method (Task 99)
     */
    paymentMethod: string | null;
    /** The invoice's own method — it is what guards approval */
    paymentMethodId: number | null;
    /** Notes at the level of the whole invoice — different from the line's notes */
    notes: string | null;
    receipts: ReceiptFile[];
    lines: InvoiceLine[];
    refundedTotal: number;
    refundableRemaining: number;
    isFullyRefunded: boolean;
    /**
     * What was actually collected on the invoice (the sum of its payments, or the total if settled
     * at the sale)
     */
    paidAmount: number;
    /** What the customer still owes */
    paymentRemaining: number;
    /** What a percentage extra discount is computed on — the total before it, without delivery. */
    discountBase: number;
    /** Task 182: the smallest partial payment accepted, or null when any amount is accepted. */
    minPayment: number | null;
    canRecordPayment: boolean;
    canDiscount: boolean;
    payments?: InvoicePayment[];
    canRefund: boolean;
    canApprovePayment: boolean;
    /** The number of the quotation the invoice was converted from, if any */
    quotationNumber: string | null;
    canEdit: boolean;
    /**
     * The accountant edits neither services nor prices — these two are left to them on an
     * employee's invoice
     */
    canEditCustomer: boolean;
    canEditPaymentMethod: boolean;
    /** Editing each payment's method — for an invoice settled by payments (Task 99) */
    canEditPaymentRows: boolean;
    canReturn: boolean;
    /** Task 135 — the employee's last return request on the invoice (Task 185: approved from it) */
    returnRequest: ReturnRequestItem | null;
    refunds?: InvoiceRefund[];
    branch: InvoiceBranch;
}

export interface InvoiceListItem {
    id: number;
    type: InvoiceType;
    /** Task 314: products in a service invoice — all its lines, some, or none (null) */
    lineMix: 'all' | 'some' | null;
    typeLabel: string;
    serviceNames: string[];
    invoiceNumber: string;
    totalAmount: number;
    /**
     * What was collected on the invoice, and what the customer still owes (zero for cancelled and
     * returned ones)
     */
    paidAmount: number;
    remainingAmount: number;
    /**
     * The sum of what was refunded on the invoice — above zero with a status other than "returned"
     * means a partial refund
     */
    refundedAmount: number;
    /** Task 173: the total materials cost — for reviewers alone, null for product invoices */
    materialsTotal?: number | null;
    /** Task 293: the owner's commission on what was collected so far — absent for whoever may not see it */
    commission?: number | null;
    hasPendingReturnRequest: boolean;
    status: InvoiceStatus;
    statusLabel: string;
    /** Why a reviewer rejected the invoice — service invoices only. */
    cancellationReason: string | null;
    customerId: number | null;
    customerName: string | null;
    customerPhone: string | null;
    customerTaxNumber: string | null;
    employeeName: string | null;
    /** Super-admins only — omitted from the payload for every other role. */
    branchName?: string | null;
    createdAt: string;
    /** The date the work is due to the customer — service invoices only */
    deliveryAt: string | null;
    deliveryStatus: DeliveryStatus | null;
    /** The actual work delivery stamp (Task 31) */
    deliveredAt: string | null;
    canDeliver: boolean;
    canEdit: boolean;
    canReturn: boolean;
    /** Owner of an invoice that is already returned — the control shows, disabled. */
    returnLocked: boolean;
    canEditCustomer: boolean;
    /** The invoice's payment method, or null if not set yet */
    paymentMethodName: string | null;
    /** May the user approve this invoice from the list row (services, unsettled, a reviewer) */
    canApprove: boolean;
    /**
     * What it lacks before approval: 'method' a payment method, 'receipt' a transfer receipt, or
     * null
     */
    approveBlockedReason: 'method' | 'receipt' | null;
    /** The internal thread's unread messages (Task 100) — zero for products */
    unreadMessages: number;
}

export interface PaginatedInvoice {
    data: InvoiceListItem[];
    links: Record<string, string | null>;
    meta: Record<string, unknown>;
}

export interface InvoiceFilters {
    search?: string;
    type?: string;
    status?: string;
    date_from?: string;
    date_to?: string;
    /** Task 114 — HH:mm, hours of every day in the range */
    time_from?: string;
    time_to?: string;
    branch_id?: string;
    /** 'today' | 'overdue' | 'delivered' — filtering by delivery date */
    delivery?: string;
    /** The invoice's creator */
    user_id?: string;
    payment_method_id?: string;
    /** The branch_services id — filtering by service excludes product invoices */
    branch_service_id?: string;
    /** Task 196 — '1': invoices with a delivery request awaiting approval */
    pending_shipments?: string;
    /** Task 207 — 'any': invoices with internal notes */
    messages?: string;
}
