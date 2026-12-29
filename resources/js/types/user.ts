export interface ManagedUser {
    id: number;
    name: string;
    username: string;
    email: string;
    phone: string | null;
    branchId: number | null;
    branchName: string | null;
    role: string | null;
    roleLabel: string | null;
    /** Holds the agent role — alone (role === 'agent') or on top of a staff role. */
    isAgent: boolean;
    /** Task 312: what the super admin granted a products manager */
    permissions?: string[];
    salary: number;
    baseCommissionPct: number;
    referralCommissionPct: number;
    joinedDate: string | null;
    notes: string | null;
    notesExcerpt: string | null;
    isActive: boolean;
    createdAt: string;
}

export interface RoleOption {
    value: string;
    label: string;
    /** What may be granted with this role — sent to the super admin alone, for a products manager (Task 312) */
    permissions?: { value: string; label: string }[];
}

export interface BranchOption {
    id: number;
    name: string;
}

export interface PaginatedUser {
    data: ManagedUser[];
    links: Record<string, string | null>;
    meta: Record<string, unknown>;
}

export interface UserCommissionSummary {
    totalEarned: number;
    totalPaid: number;
    pending: number;
}

export interface UserSalesSummary {
    serviceCount: number;
    serviceTotal: number;
    productCount: number;
    productTotal: number;
}

export interface UserInvoiceHistoryItem {
    id: number;
    type: 'service' | 'product';
    invoice_number: string;
    total_amount: number | string;
    status: string;
    created_at: string;
}

export interface UserServiceCommission {
    branchServiceId: number;
    serviceName: string;
    baseCommissionPct: number;
    commissionPct: number | null;
    /** A fixed amount per unit instead of the percentage — null = percentage */
    commissionAmount: number | null;
    /** A service that is a stock product — shown in the products section */
    isProduct: boolean;
}

export interface UserCommissionLedgerItem {
    id: number;
    amount: number | string;
    source_type: string;
    earned_at: string;
    paid_at: string | null;
}
