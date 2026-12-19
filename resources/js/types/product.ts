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
    /** النقل بين الفروع: ما سُلِّم إلى هذا الفرع ولم يُستلم — خارج الرصيد */
    inTransit: number;
    /** تاسك 269: صافي المباع في المدّة — مع فلتر «الأكثر/الأقل مبيعاً» وحده */
    soldQty: number | null;
    /** تاسك 272: مع فلتر «راكدة» — الفرع الأكثر استهلاكاً للبطاقة في المدّة */
    topConsumer?: { branchId: number; branch: string; qty: number } | null;
    /** تاسك 276: محجوز لفواتير خدمات غير مسدّدة، والمطلوب من الموردين، والتالف */
    reserved: number;
    onOrder: number;
    damaged: number;
    /** البطاقة الرئيسية المشتركة بين الفروع */
    productMasterId: number | null;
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

export interface ProductMasterBranchRow {
    productId: number;
    branchId: number;
    branchName: string | null;
    sellingPrice: number;
    costPrice: number;
    /** تاسك 274: البيع قبل الضريبة، وهامش الربح عليه (%) */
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

/** البطاقة الرئيسية — مشتركة بين الفروع، ولكل فرعٍ مربوط صفُّه. */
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
