import { type PriceTier } from '@/lib/invoice';

/** تاسك 80: التسعير بالوحدة، أو بمقاسٍ — مترٌ مربع (بُعدان) أو طولي (بُعد). */
export type ServicePricingType = 'unit' | 'sqm' | 'linear';

/** خامة مخزون تستهلكها الخدمة — تُخصم عند اعتماد الفاتورة (تاسك 50). */
export interface BranchServiceMaterial {
    productId: number;
    productName: string | null;
    unitName: string | null;
    /** الكمية المستهلكة لكل وحدة محاسَب عليها في السطر (قطعة، أو م² لخدمة بالمتر) */
    qtyPerUnit: number;
    /** نسبة الهالك — فاقد القصّ وضبط الألوان، تُضاف فوق الكمية عند الخصم */
    wastePct: number;
}

/** منتج من مخزون الفرع، كما يظهر في منتقي الخامات. */
export interface BranchProductOption {
    id: number;
    name: string;
    sku: string;
    unitName: string | null;
    isSqm: boolean;
    pricingType: ServicePricingType;
    sellingPrice: number;
    costPrice: number;
    /** مربوطٌ بخدمة من قبل — لا يُعرض في «تحويل إلى منتجات» */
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
    /** أعلى سعر بيع مسموح للموظف — null = مفتوح. لخدمة م² هو سقف سعر المتر. */
    maxSellingPrice: number | null;
    /** أقل سعر بيع مسموح للموظف — null = بلا أرضية. لخدمة م² هو أرضية سعر المتر. */
    minSellingPrice: number | null;
    pricingType: ServicePricingType;
    pricePerSqm: number;
    /** تاسك 241: شرائح السعر حسب الكمية */
    priceTiers: PriceTier[];
    agentCommissionPerSqm: number;
    /** ready-made detail phrases shown as the POS placeholder for this service */
    noteExamples: string[];
    /** هل للخدمة خامات، وتكلفتها الافتراضية للوحدة الواحدة */
    hasMaterials: boolean;
    materialsCost: number;
    /** خامات المخزون المرتبطة بالخدمة — مستقلة عن materialsCost المحاسبي */
    materials: BranchServiceMaterial[];
    isActive: boolean;
    /** تاسك 116: حالة القالب عند مدير النظام — معطَّلٌ يمنع البيع في كل الفروع. */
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
    /** تاسك 241 — الخادم لا يمسّ الشرائح بلا الحقل. */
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
