import type { EnumOption } from '.';

export type { EnumOption };

export interface EmployeeOption {
    id: number;
    name: string;
    branchName?: string | null;
}

export interface IncentiveTier {
    threshold: number;
    value: number;
    /** This tier's bonus in SAR. */
    bonus: number;
    /** Task 214: the achieved amount reaches it now. */
    reached: boolean;
    paidAt: string | null;
    paidBy: string | null;
}

export interface IncentivePlan {
    id: number;
    userId: number;
    userName: string | null;
    branchId: number;
    branchName?: string | null;
    periodMonth: number;
    periodYear: number;
    periodLabel: string;
    targetAmount: number;
    bonusType: string;
    bonusTypeLabel: string;
    bonusValue: number;
    achievedAmount: number;
    progressPct: number;
    bonusAmount: number;
    /** Task 230: the highest reached tier's bonus − what was paid for the plan. */
    payableNow: number;
    /**
     * Task 283: what is deducted from this payment (the difference of earlier bonuses whose refund
     * was edited after they were paid).
     */
    carryDeduction: number;
    /** What this plan owes, to be deducted from a later bonus. */
    carryDue: number;
    /** What was settled: positive was deducted from this plan, negative was recovered on its behalf. */
    carrySettled: number;
    status: string;
    statusLabel: string;
    isTargetMet: boolean;
    /** Task 105: the tiers ordered by threshold — the lowest is targetAmount/bonusValue. */
    tiers: IncentiveTier[];
    /** The highest reached tier's number (from 1), or null. */
    reachedTier: number | null;
    nextTier: { number: number; threshold: number; remaining: number } | null;
    notes: string | null;
    paidAmount: number | null;
    paidAt: string | null;
    paidBy: string | null;
}

export interface PaginatedIncentivePlan {
    data: IncentivePlan[];
    links: Record<string, string | null>;
    meta: Record<string, unknown>;
}

/**
 * Task 74: a deduction applied to an employee — a separate item next to incentives that touches
 * neither commission nor bonus.
 */
export type DeductionReasonOption = EnumOption;

export interface EmployeeDeduction {
    id: number;
    userId: number;
    userName: string | null;
    branchId: number;
    branchName?: string | null;
    amount: number;
    reason: string;
    reasonLabel: string;
    reasonNote: string | null;
    /** The reason as read: the label, with the "other" text appended to it. */
    reasonText: string;
    deductedBy: string | null;
    deductedAt: string | null;
    /** Task 126: the raw one (Y-m-d) for the date field in the edit dialog. */
    deductedAtDate: string | null;
    notes: string | null;
    history: DeductionHistoryEntry[];
}

/** Task 126: a single edit of a deduction entry — a line per changed field, read from the server. */
export interface DeductionHistoryEntry {
    id: number;
    byName: string | null;
    at: string;
    changes: { label: string; old: string; new: string }[];
}

export interface PaginatedEmployeeDeduction {
    data: EmployeeDeduction[];
    links: Record<string, string | null>;
    meta: Record<string, unknown>;
}
