import { type PriceTier } from '@/lib/invoice';
import { type ServicePricingType } from '@/types/branch-service';

export interface ProductSaleSettings {
    maxDiscountPct: number;
    maxSellingPrice: number | null;
    minSellingPrice: number | null;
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
    /** بالقطعة، أو بالمتر المربع/الطولي — سعره حينها سعرُ المتر (تاسك 51) */
    pricingType: ServicePricingType;
    /** وحدة الشراء الاختيارية ومعاملها: كم وحدةَ مخزون فيها (كرتون = 12 قطعة) */
    purchaseUnitId: number | null;
    purchaseUnitName: string | null;
    purchaseUnitFactor: number | null;
    costPrice: number;
    sellingPrice: number;
    /** تاسك 241: شرائح السعر حسب الكمية */
    priceTiers: PriceTier[];
    minStockLevel: number;
    currentStock: number;
    barcode: string | null;
    isActive: boolean;
    /** يُباع أيضاً من شاشة الموظف كخدمة */
    soldAsService: boolean;
    serviceCommissionPct?: number | null;
    /** المنتج المربوط بخدمة — تُدار عمولاته وإعدادات بيعه من شاشة المنتجات */
    branchServiceId?: number | null;
    saleSettings?: ProductSaleSettings | null;
    valuation: number;
}

export interface PaginatedProduct {
    data: Product[];
    links: Record<string, string | null>;
    meta: Record<string, unknown>;
}
