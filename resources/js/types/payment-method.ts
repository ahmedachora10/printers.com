import { type BranchScoped } from '@/components/branch-scope-field';

/** Task 59/242: empty branches = a general method every branch inherits. */
export interface PaymentMethod extends BranchScoped {
    id: number;
    name: string;
    isActive: boolean;
    requiresAttachment: boolean;
    /** A cash method — the sales report subtracts expenses from these methods alone (Task 97) */
    isCash: boolean;
    /**
     * A network method — its balancing is entered by hand for each device in the account
     * reconciliation (Task 121)
     */
    isNetwork: boolean;
    /** May the current user edit it — decided by the server, not by the role in the UI. */
    canEdit: boolean;
}

export interface AppSettingsGeneralData {
    appName: string | null;
    defaultVatPct: string | null;
}

export interface AppSettingsInventoryData {
    minStockAlertThreshold: string | null;
    /** Task 266: the general alert percentage (yellow above the minimum) */
    stockWarningPct: string | null;
}

export interface AppSettingsLoyaltyData {
    isActive: boolean;
    earningRate: number;
    redemptionRate: number;
    minRedemptionPoints: number;
    /** null = points do not expire */
    expiryMonths: number | null;
    bronzeThreshold: number;
    silverThreshold: number;
    goldThreshold: number;
    bronzeDiscountPct: number;
    silverDiscountPct: number;
    goldDiscountPct: number;
}
