export type ReturnRequestStatus = 'pending' | 'completed' | 'rejected';

/** Task 135 — a service invoice return request raised by the employee. */
export interface ReturnRequestItem {
    id: number;
    invoiceId: number;
    invoiceNumber: string | null;
    branchId: number;
    /** What would be refunded if approved now, or the refund's amount after completion */
    amount: number;
    paymentMethodName: string | null;
    reason: string | null;
    status: ReturnRequestStatus;
    statusLabel: string;
    requesterName: string | null;
    deciderName: string | null;
    rejectionReason: string | null;
    createdAt: string | null;
    decidedAt: string | null;
    canDecide: boolean;
}

export interface PaginatedReturnRequest {
    data: ReturnRequestItem[];
    links: Record<string, string | null>;
    meta: Record<string, unknown>;
}
