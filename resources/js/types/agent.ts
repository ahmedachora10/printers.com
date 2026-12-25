export type AgentType = 'individual' | 'company';
export type AgentDiscountMode = 'discount' | 'rebate';
export type AgentDiscountType = 'percentage' | 'fixed';

/**
 * The terms an agent works on inside one branch. An agent may be linked to
 * several branches, each with its own mode and rate — this link, not `branchId`,
 * decides where the agent may be put on an invoice.
 */
export interface AgentBranchTerms {
    branchId: number;
    branchName: string;
    discountMode: AgentDiscountMode | null;
    discountType: AgentDiscountType | null;
    rate: number;
    /** Task 69: subtracting the line's materials cost from the percentage commission's base. */
    deductMaterials: boolean;
}

export interface Agent {
    id: number;
    name: string;
    username: string;
    email: string | null;
    phone: string | null;
    branchId: number | null;
    branchName: string | null;
    isActive: boolean;
    agentType: {
        value: AgentType;
        label: string;
    } | null;
    discountMode: {
        value: AgentDiscountMode;
        label: string;
    } | null;
    discountType: {
        value: AgentDiscountType;
        label: string;
    } | null;
    rate: number;
    branches: AgentBranchTerms[];
    commercialRegNo: string | null;
    createdAt: string;
}

export interface PaginatedAgent {
    data: Agent[];
    links: Record<string, string | null>;
    meta: Record<string, unknown>;
}

export type { EnumOption } from '.';
