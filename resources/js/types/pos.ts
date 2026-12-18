export interface PosProduct {
    id: number;
    name: string;
    sku: string;
    /** سعر القطعة، أو سعر المتر المربع للمنتج المسعّر بالمساحة */
    sellingPrice: number;
    /** تاسك 241: شرائح السعر حسب الكمية */
    priceTiers: PriceTier[];
    currentStock: number;
    /** تاسك 276: محجوز لفواتير خدمات الفرع غير المسدّدة — تنبيهٌ لا منع */
    reservedStock: number;
    unitName: string | null;
    /** منتج يُباع ويُخصم من المخزون بالقطعة أو بالمتر المربع (تاسك 51) أو بالمتر الطولي */
    pricingType: ServicePricingType;
}

// نوع التسعير مصدره ملفّ خدمات الفرع — تعريفٌ واحد لا نسختان تفترقان (تاسك 80).
export type { ServicePricingType } from './branch-service';
import { type LineUnitPriceBasis, type PriceTier } from '@/lib/invoice';
import { type ServicePricingType } from './branch-service';

/** How a line's commission-owner (agent) share is computed. */
export type LineAgentCommissionType = 'percentage' | 'fixed' | 'per_sqm';

export interface PosService {
    id: number;
    name: string;
    baseCommissionPct: number;
    /** عمولة الموظف مبلغٌ ثابت للوحدة بدل النسبة — null = نسبة */
    commissionFixed?: number | null;
    maxDiscountPct: number;
    /** سقف سعر البيع للموظف — null يعني السعر مفتوح. لخدمة م² هو سقف سعر المتر. */
    maxSellingPrice: number | null;
    /** أرضية سعر البيع للموظف — null يعني بلا أرضية. لخدمة م² هي أرضية سعر المتر. */
    minSellingPrice: number | null;
    pricingType: ServicePricingType;
    pricePerSqm: number;
    /** تاسك 241: شرائح السعر حسب الكمية */
    priceTiers: PriceTier[];
    /** منتجٌ يُباع كخدمة — سطره يبدأ بسعر بيع المنتج (pricePerSqm) لا بصفر */
    productId: number | null;
    /** اسم تصنيف المنتج في المخزون — تُجمَع به بطاقات «المنتجات كخدمة» */
    productCategory: string | null;
    /** تاسك 281: أول صورة لبطاقة المنتج — تظهر في سطر الفاتورة وتُكبَّر بالضغط */
    imageUrl: string | null;
    /** تاسك 282: رصيد بطاقة المنتج في الفروع الأخرى المرتبطة — كميات فقط */
    otherBranchesStock: { branchName: string; stock: number }[];
    agentCommissionPerSqm: number;
    /** تاسك 153: عمولة المندوب المحدَّدة لهذه الخدمة، بمعرّف المندوب — مقفلة على الموظف */
    agentTerms: Record<number, { type: LineAgentCommissionType; value: number }>;
    /** ready-made detail phrases set by the branch admin for this service */
    noteExamples: string[];
    /** خدمة رفعها هذا الموظف أعلى قائمته (تاسك 76) */
    isFavorite: boolean;
    /** هل للخدمة خامات، وتكلفتها الافتراضية للوحدة الواحدة */
    hasMaterials: boolean;
    materialsCost: number;
    /** تكلفة خامات صفرٌ على خدمةٍ لها خامات = يكتبها الموظف لكل فاتورة (تاسك 77) */
    materialsCostIsOpen: boolean;
    /** خامات المخزون التي تستهلكها الخدمة، ومتاحُ كلٍّ منها لحظةَ فتح الشاشة */
    materials: ServiceMaterialOption[];
}

/** خامة مخزون على خدمة، كما تصل نقطةَ البيع للتحذير من نقص الرصيد. */
export interface ServiceMaterialOption {
    productId: number;
    name: string;
    unitName: string | null;
    qtyPerUnit: number;
    wastePct: number;
    /** لقطةُ رصيدٍ وقتَ فتح الشاشة — إرشادية، والفحص الحقيقي عند الاعتماد */
    availableStock: number;
    /** تاسك 276: ما تحجزه فواتير الفرع غير المسدّدة من الرصيد أعلاه */
    reservedStock: number;
}

export interface ServiceCartLine {
    key: string;
    /** null for a manual line whose service has not been picked yet */
    branchServiceId: number | null;
    name: string;
    /** free-text detail printed under the service name on the invoice */
    notes: string;
    /** placeholder hints for `notes`, carried over from the picked service */
    noteExamples: string[];
    unitPrice: number;
    qty: number;
    discountPct: number;
    maxDiscountPct: number;
    /** سقف سعر البيع للموظف — null يعني السعر مفتوح. لخدمة م² هو سقف سعر المتر. */
    maxSellingPrice: number | null;
    /** أرضية سعر البيع للموظف — null يعني بلا أرضية. لخدمة م² هي أرضية سعر المتر. */
    minSellingPrice: number | null;
    baseCommissionPct: number;
    /** عمولة الموظف مبلغٌ ثابت للوحدة بدل النسبة — null = نسبة */
    commissionFixed?: number | null;
    /** تكلفة الخامات لهذا السطر — داخلية، تُخصم من أساس عمولة الموظف فقط */
    hasMaterials: boolean;
    /** المبلغ للوحدة الواحدة؛ يُضرب في الكمية */
    materialsCost: number;
    /** خدمة تكلفتها تُحدَّد وقت البيع، فتُفتح الخانة للموظف على هذا السطر (تاسك 77) */
    materialsCostIsOpen: boolean;
    /** خامات المخزون التي سيستهلكها السطر — للتحذير وحده، لا تُرسَل للخادم */
    materials: ServiceMaterialOption[];
    isManual: boolean;
    pricingType: ServicePricingType;
    pricePerSqm: number;
    /** تاسك 241: شرائح الخدمة — تملأ السعر وحدّيه حسب وحدات السطر */
    priceTiers: PriceTier[];
    /** السعر من الشريحة (يُعاد مع الكمية والمقاس)؛ false بعد أن يكتبه الكاشير */
    tierPriced: boolean;
    agentCommissionPerSqm: number;
    widthCm: number | null;
    heightCm: number | null;
    /** تاسك 251: أصحاب العمولة على السطر (اختياري)، كلٌّ بشروطه */
    agents: LineAgentEntry[];
}

/** صاحب عمولةٍ على سطر خدمة: المندوب ونوع عمولته وقيمتها. */
export interface LineAgentEntry {
    agentId: number;
    type: LineAgentCommissionType;
    value: number;
}

export interface PosCustomer {
    id: number;
    /** من عملاء فرع نقطة البيع؟ false: وُجد بجواله في فرعٍ آخر، فيُملأ عابراً ويُربط عند الحفظ */
    linked: boolean;
    fullName: string;
    phone: string;
    taxNumber: string | null;
    agentId: number | null;
    pointsBalance: number;
    /** المحجوز على فواتير هذا العميل التي لم تُعتمد بعد — نقاطه لم تُخصم منه بعد */
    reservedPoints: number;
    /** pointsBalance − reservedPoints: ما يمكن استبداله فعلاً على فاتورة جديدة */
    availablePoints: number;
    tier: string;
    tierLabel: string;
    tierDiscountPct: number;
    loyaltyEligible: boolean;
    /** دفتر عناوين العميل (تاسك 93) — يسافر مع البطاقة فلا رحلة ثانية لجلبه */
    addresses: PosCustomerAddress[];
}

/** عنوانٌ محفوظ في دفتر العميل، يحمل شريحة توصيله (تاسك 93). */
export interface PosCustomerAddress {
    id: number;
    label: string | null;
    address: string;
    locationUrl: string | null;
    /** «المكتب — طريق الملك فهد» — ما يُعرض في المنتقي */
    displayLabel: string;
    /** اختيار العنوان يملأ الشريحة وسعرها بلا مسافة تُقدَّر */
    deliveryZoneId: number | null;
    isDefault: boolean;
}

/** مزوّد توصيل متاح في الفرع. */
export interface PosShippingProvider {
    id: number;
    name: string;
    typeLabel: string;
}

/** شريحة سعر توصيل: حيٌّ باسمه أو مدىً بالكيلومترات. */
export interface PosShippingZone {
    id: number;
    name: string;
    type: 'area' | 'distance';
    fromKm: number | null;
    toKm: number | null;
    rangeLabel: string | null;
    /** شاملٌ للضريبة كسائر أسعار النظام (تاسك 37) */
    price: number;
}

export interface PosLoyalty {
    active: boolean;
    redemptionRate: number;
    minRedemptionPoints: number;
}

export type AgentDiscountMode = 'discount' | 'rebate';
export type AgentDiscountType = 'percentage' | 'fixed';

export interface PosAgent {
    id: number;
    name: string;
    discountMode: AgentDiscountMode | null;
    discountType: AgentDiscountType;
    rate: number;
    /**
     * تاسك 69: تُطرح تكلفة خامات السطر من قاعدة عمولته قبل تطبيق النسبة — كما
     * في عمولة الموظف. لا أثر لها على العمولة بمبلغ ثابت ولا بعمولة المتر.
     */
    deductMaterials: boolean;
}

export interface PosPaymentMethod {
    id: number;
    name: string;
    requiresAttachment: boolean;
}

/** A DUE service invoice seeded into the POS form for its owner to re-edit. */
export interface EditServiceInvoiceLine {
    branchServiceId: number;
    name: string;
    notes: string | null;
    noteExamples: string[];
    qty: number;
    unitPrice: number;
    discountPct: number;
    maxDiscountPct: number;
    /** سقف سعر البيع للموظف — null يعني السعر مفتوح. لخدمة م² هو سقف سعر المتر. */
    maxSellingPrice: number | null;
    /** أرضية سعر البيع للموظف — null يعني بلا أرضية. لخدمة م² هي أرضية سعر المتر. */
    minSellingPrice: number | null;
    baseCommissionPct: number;
    /** عمولة الموظف مبلغٌ ثابت للوحدة بدل النسبة — null = نسبة */
    commissionFixed?: number | null;
    /** لقطة الخامات المحفوظة على السطر — لا القيمة الافتراضية للخدمة */
    hasMaterials: boolean;
    materialsCost: number;
    /** خدمة السطر تكلفتها تُحدَّد وقت البيع (تاسك 77) */
    materialsCostIsOpen: boolean;
    pricingType: ServicePricingType;
    pricePerSqm: number;
    priceTiers?: PriceTier[];
    agentCommissionPerSqm: number;
    widthCm: number | null;
    heightCm: number | null;
    agents: LineAgentEntry[];
}

/** عرض سعر مفتوح على شاشة نقطة البيع: يُحرَّر (edit)، أو يُحوَّل إلى فاتورة جديدة (convert). */
export interface PosQuotation {
    /** null لعرضٍ جديد لم يُحفظ بعد */
    id: number | null;
    number: string | null;
    mode: 'edit' | 'convert';
}

export interface EditServiceInvoice {
    /** null حين تُبذر الشاشة من عرض سعر لا من فاتورة محفوظة */
    id: number | null;
    invoiceNumber: string;
    /** موظف الفاتورة — تعرضه اللافتة حين يفتحها مراجعٌ لا صاحبُها (تاسك 70) */
    employeeName: string | null;
    /** هل الفاعل هو صاحب الفاتورة؟ */
    isOwn: boolean;
    /** حالتها — التعديل لا يغيّرها */
    statusLabel: string;
    customer: PosCustomer | null;
    agentIds: number[];
    coupon: { code: string; type: 'percentage' | 'fixed'; value: number } | null;
    pointsRedeemed: number;
    manualDiscount: number;
    paymentMethodId: number | null;
    hasReceipt: boolean;
    /** ملاحظات على مستوى الفاتورة كاملة — تختلف عن ملاحظات السطر */
    notes: string | null;
    /** لم تعد تُعاد إلى شاشة التعديل (تاسك 100): ما يُكتب في الخانة رسالةٌ جديدة في المحادثة */
    internalNotes?: string | null;
    /** موعد تسليم العمل بصيغة «YYYY-MM-DD HH:MM» كما يقرأه المنتقي */
    deliveryAt: string | null;
    /** طلبات التوصيل كما حُفظت (تاسك 93، 170) — «التوصيل» غير «موعد التسليم» أعلاه */
    shipments: EditServiceInvoiceShipment[];
    helpers: InvoiceHelper[];
    lines: EditServiceInvoiceLine[];
}

/** موظفٌ ساعد في الفاتورة: حصّته مبلغٌ بالريال شاملاً الضريبة أو نسبةٌ من الإجمالي. */
export interface InvoiceHelper {
    userId: number;
    branchServiceId: number;
    shareType: 'amount' | 'percentage';
    shareValue: number;
}

/** تاسك 170 — طلب توصيلٍ محفوظ؛ `id` يُعاد مع الحفظ فتبقى تسوية سائقه مربوطةً به. */
export interface EditServiceInvoiceShipment {
    /** null لطلبٍ آتٍ من عرض سعر — يُنشأ مع الفاتورة */
    id: number | null;
    providerId: number | null;
    zoneId: number | null;
    fee: number;
    distanceKm: number | null;
    customerAddressId: number | null;
    address: string | null;
}

/** فاتورة منتجات يعيد فتحها مدير الفرع أو مدير النظام للتعديل. */
export interface EditProductInvoice {
    /** null حين تُبذر الشاشة من عرض سعر لا من فاتورة محفوظة */
    id: number | null;
    invoiceNumber: string;
    customer: PosCustomer | null;
    agentId: number | null;
    coupon: { code: string; type: 'percentage' | 'fixed'; value: number } | null;
    pointsRedeemed: number;
    manualDiscount: number;
    paymentMethodId: number | null;
    hasReceipt: boolean;
    notes: string | null;
    internalNotes: string | null;
    lines: CartLine[];
}

export interface CartLine {
    key: string;
    productId: number | null;
    name: string;
    sku: string;
    /** سعر الوحدة — سعر المتر المربع لسطر المنتج المسعّر بالمساحة */
    unitPrice: number;
    /** الكمية المحاسَب عليها: عدد القطع، أو المساحة بالمتر المربع لسطر بالمتر */
    qty: number;
    discountPct: number;
    /** null for manual lines (no stock cap) */
    maxStock: number | null;
    unitName: string | null;
    isManual: boolean;
    /** سطر منتج مسعّر بالمتر — كميته مشتقّة من المقاس (المربع مقاسان، والطولي طولٌ في widthCm) × عدد القطع */
    pricingType: ServicePricingType;
    widthCm: number | null;
    heightCm: number | null;
    /** عدد القطع بهذا المقاس — لسطر المتر المربع وحده */
    pieces: number;
    /** تاسك 241: السعر من شريحة الكمية (يُعاد مع الكمية)؛ غائب/false بعد أن يكتبه الكاشير */
    tierPriced?: boolean;
}

export interface PosInvoiceLine {
    name: string;
    notes?: string | null;
    sku: string | null;
    qty: number;
    unitPrice: number;
    /** ما يقيسه السعر أعلاه: سعر متر مربع أو طولي، و null سعر وحدة/قطعة */
    unitPriceBasis?: LineUnitPriceBasis;
    widthCm?: number | null;
    heightCm?: number | null;
    /** عدد القطع لسطر المنتج المسعّر بالمتر — الكمية أعلاه مساحتها الإجمالية */
    pieces?: number | null;
    discountPct: number;
    subtotal: number;
}

export interface PosInvoice {
    invoiceNumber: string;
    createdAt: string | null;
    status: string;
    statusLabel: string;
    subtotal: number;
    tierDiscountAmount: number;
    couponDiscount: number;
    agentDiscount: number;
    pointsDiscount: number;
    /** خصمٌ إضافي بعد البيع (عند التحصيل) — ApplyInvoiceDiscountAction. */
    manualDiscount: number;
    vatPct: number;
    vatAmount: number;
    totalAmount: number;
    /**
     * رسم التوصيل شاملاً الضريبة (تاسك 93). اختياريّ لأن إيصال المنتجات يشترك
     * في هذا النوع وهو بلا شحن.
     */
    shippingFee?: number | null;
    /** العربون وما بقي على العميل — يُطبعان تحت الإجمالي متى قُبضت دفعة */
    hasPayments: boolean;
    paidAmount: number;
    paymentRemaining: number;
    /** الموظف صاحب الفاتورة — مَن أنشأها، لا مَن يطبعها */
    userName: string | null;
    customerName: string | null;
    customerPhone: string | null;
    /** يميّز الفاتورة الضريبية (B2B) عن المبسطة (B2C) في ورقة الطباعة */
    customerTaxNumber: string | null;
    paymentMethod: string | null;
    /** ملاحظات على مستوى الفاتورة كاملة — تُطبع أسفل جدول البنود */
    notes: string | null;
    /** موعد تسليم العمل للعميل — يُطبع مع بيانات الفاتورة */
    deliveryAt?: string | null;
    lines: PosInvoiceLine[];
}

export interface PosBranch {
    name: string | null;
    phone: string | null;
    address: string | null;
    commercialRegNo: string | null;
    taxNumber: string | null;
    /** شعار الفرع كما يُطبع أعلى الإيصال — null إن لم يرفع الفرع شعاراً */
    logoUrl: string | null;
}
