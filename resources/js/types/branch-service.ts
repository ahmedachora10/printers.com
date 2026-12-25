import { type PriceTier } from '@/lib/invoice';

/** Task 80: pricing per unit, or by dimensions — a square meter (two dimensions) or linear (one). */
export type ServicePricingType = 'unit' | 'sqm' | 'linear';

/** A stock material the service consumes — deducted when the invoice is approved (Task 50). */
export interface BranchServiceMaterial {
    productId: number;
    productName: string | null;
    unitName: string | null;
    /** The quantity consumed per billed unit on the line (a piece, or m² for a service by the meter) */
    qtyPerUnit: number;
    /**
     * The waste percentage — lost to trimming and color setup, added on top of the quantity at
     * deduction
     */
    wastePct: number;
}

/** A product from the branch's stock, as shown in the materials picker. */
export interface BranchProductOption {
    id: number;
    name: string;
    sku: string;
    unitName: string | null;
    isSqm: boolean;
    pricingType: ServicePricingType;
    sellingPrice: number;
    costPrice: number;
    /** Already linked to a service — not offered in "convert to products" */
    linked: boolean;
}

export interface BranchService {
    id: number;
    branchId: number;
    branchName: string | null;
    serviceTemplateId: number;
    serviceTemplateName: string | null;
    baseCommissionPct: number;
    maxDiscountPct: number;
    /**
     * The highest selling price allowed for the employee — null = open. For an m² service it is the
     * meter price cap.
     */
    maxSellingPrice: number | null;
    /**
     * The lowest selling price allowed for the employee — null = no floor. For an m² service it is
     * the meter price floor.
     */
    minSellingPrice: number | null;
    pricingType: ServicePricingType;
    pricePerSqm: number;
    /** Task 241: price tiers by quantity */
    priceTiers: PriceTier[];
    agentCommissionPerSqm: number;
    /** ready-made detail phrases shown as the POS placeholder for this service */
    noteExamples: string[];
    /** Whether the service has materials, and their default cost per unit */
    hasMaterials: boolean;
    materialsCost: number;
    /** The stock materials linked to the service — independent of the accounting materialsCost */
    materials: BranchServiceMaterial[];
    isActive: boolean;
    /**
     * Task 116: the template's status at the super admin's — a disabled one blocks selling in every
     * branch.
     */
    templateIsActive: boolean;
    createdAt: string | null;
    updatedAt: string | null;
}

export interface BranchServiceFormData {
    service_template_id: number;
    branch_id: number;
    base_commission_pct: number;
    max_discount_pct: number;
    max_selling_price: number | null;
    min_selling_price: number | null;
    pricing_type: ServicePricingType;
    price_per_sqm: number;
    /** Task 241 — the server does not touch the tiers without the field. */
    price_tiers?: PriceTier[];
    agent_commission_per_sqm: number;
    note_examples: string[];
    has_materials: boolean;
    materials_cost: number;
    is_active: boolean;
    [key: string]: number | boolean | ServicePricingType | string[] | PriceTier[] | null | undefined;
}

export interface BranchServiceUpdateData {
    base_commission_pct: number;
    max_discount_pct: number;
    max_selling_price: number | null;
    min_selling_price: number | null;
    pricing_type: ServicePricingType;
    price_per_sqm: number;
    price_tiers: PriceTier[];
    agent_commission_per_sqm: number;
    note_examples: string[];
    has_materials: boolean;
    materials_cost: number;
    is_active: boolean;
    [key: string]: number | boolean | ServicePricingType | string[] | PriceTier[] | null;
}
