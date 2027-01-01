import { type PriceTier } from '@/lib/invoice';
import { type ServicePricingType } from '@/types/branch-service';

export interface ProductSaleSettings {
    maxDiscountPct: number;
    maxSellingPrice: number | null;
    minSellingPrice: number | null;
    /** The product's cost comes off the employee's commission base */
    deductMaterials: boolean;
    noteExamples: string[];
}

export interface Product {
    id: number;
    sku: string;
    branchId: number;
    name: string;
    categoryId: number;
    categoryName: string;
    unitId: number;
    unitName: string;
    /** By the piece, or by the square/linear meter — its price is then the meter price (Task 51) */
    pricingType: ServicePricingType;
    /** The optional purchase unit and its factor: how many stock units it holds (carton = 12 pieces) */
    purchaseUnitId: number | null;
    purchaseUnitName: string | null;
    purchaseUnitFactor: number | null;
    /** null when hidden from a products manager (Task 312), as is valuation */
    costPrice: number | null;
    sellingPrice: number;
    /** Task 241: price tiers by quantity */
    priceTiers: PriceTier[];
    minStockLevel: number;
    currentStock: number;
    /**
     * Transfers between branches: what was handed over to this branch and not received — outside
     * the balance
     */
    inTransit: number;
    /** Task 269: net sold over the period — with the "best/least selling" filter alone */
    soldQty: number | null;
    /** Task 272: with the "stagnant" filter — the branch that consumed the card most over the period */
    topConsumer?: { branchId: number; branch: string; qty: number } | null;
    /** Task 276: reserved for unsettled service invoices, on order from suppliers, and damaged */
    reserved: number;
    onOrder: number;
    damaged: number;
    /** The master card shared between branches */
    productMasterId: number | null;
    barcode: string | null;
    isActive: boolean;
    /** Also sold from the employee screen as a service */
    soldAsService: boolean;
    serviceCommissionPct?: number | null;
    /**
     * The product linked to a service — its commissions and sale settings are managed from the
     * products screen
     */
    branchServiceId?: number | null;
    saleSettings?: ProductSaleSettings | null;
    valuation: number | null;
}

export interface PaginatedProduct {
    data: Product[];
    links: Record<string, string | null>;
    meta: Record<string, unknown>;
}

export interface ProductMasterBranchRow {
    productId: number;
    branchId: number;
    branchName: string | null;
    sellingPrice: number;
    costPrice: number;
    /** Task 274: the sale before VAT, and the profit margin on it (%) */
    netPrice: number;
    margin: number | null;
    minStockLevel: number;
    currentStock: number;
    isActive: boolean;
    priceTiers: PriceTier[] | null;
}

export interface Option {
    id: number;
    name: string;
}

/** The master card — shared between branches, and each linked branch has its row. */
export interface ProductMaster {
    id: number;
    variantOfId: number | null;
    name: string;
    sku: string;
    barcode: string | null;
    categoryId: number;
    categoryName: string | null;
    unitId: number;
    unitName: string | null;
    pricingType: ServicePricingType;
    purchaseUnitId: number | null;
    purchaseUnitFactor: number | null;
    description: string | null;
    color: string | null;
    size: string | null;
    images?: { id: number; url: string }[];
    branches: ProductMasterBranchRow[];
    variants?: ProductMaster[];
}
