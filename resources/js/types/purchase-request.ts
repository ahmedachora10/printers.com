import { type TransferSurplus } from '@/components/transfer-surplus-hint';

export type PurchaseRequestStatus = 'pending' | 'approved' | 'rejected' | 'converted';

export interface PurchaseRequestLine {
    id: number;
    /** The effective one: the approved product if any, otherwise what the requester proposed */
    productId: number | null;
    itemName: string;
    sku?: string | null;
    qty: number;
    /** Task 67: pinned when the request was raised — pieces or square metres. */
    isSqm: boolean;
    estimatedUnitCost: number | null;
    estimatedSubtotal: number;
    notes: string | null;

    /** Task 89 — what the employee requested, untouched at approval */
    requestedItemName: string;
    requestedQty: number;
    requestedIsSqm: boolean;
    requestedUnitCost: number | null;
    requestedSku?: string | null;

    /** Task 89 — what the approver settled on (null before the decision) */
    approvedProductId: number | null;
    approvedProductName?: string | null;
    approvedSku?: string | null;
    approvedQty: number | null;
    approvedIsSqm: boolean | null;
    approvedUnitCost: number | null;
    wasSettled: boolean;
}

/** A stock movement born from approving the request (Task 68). */
export interface PurchaseRequestMovement {
    id: number;
    productName: string | null;
    qty: number;
    unitCost: number | null;
    createdAt: string | null;
}

export interface PurchaseRequest {
    id: number;
    branchId: number;
    branchName?: string | null;
    requestedByName?: string | null;
    status: PurchaseRequestStatus;
    statusLabel: string;
    notes: string | null;
    decidedByName?: string | null;
    decidedAt: string | null;
    /** Set when approval fed the stock — such a request never converts (Task 68). */
    stockFedAt: string | null;
    decisionReason: string | null;
    purchaseOrderId: number | null;
    purchaseOrderNumber?: string | null;
    purchaseOrderSupplierName?: string | null;
    createdAt: string | null;
    estimatedTotal?: number;
    linesCount?: number;
    lines?: PurchaseRequestLine[];
    stockMovements?: PurchaseRequestMovement[];
    canDecide: boolean;
    canConvert: boolean;
}

export interface PaginatedPurchaseRequest {
    data: PurchaseRequest[];
    links: Record<string, string | null>;
    meta: Record<string, unknown>;
}

export interface PrProductOption {
    id: number;
    branchId: number;
    name: string;
    sku: string | null;
    costPrice: number;
    isSqm: boolean;
    masterId: number | null;
    surplus: TransferSurplus[];
}

export interface PrSupplierOption {
    id: number;
    branchId: number;
    name: string;
}

export interface PrBranchOption {
    id: number;
    name: string;
}

export const PR_STATUS_BADGE: Record<PurchaseRequestStatus, string> = {
    pending: 'border-amber-200 bg-amber-50 text-amber-800',
    approved: 'border-green-200 bg-green-50 text-green-700',
    rejected: 'border-red-200 bg-red-50 text-red-700',
    converted: 'border-blue-200 bg-blue-50 text-blue-700',
};
