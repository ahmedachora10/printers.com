import { type ReceiptFile } from '@/components/invoices/receipt-field';
import { type DeliveryLogRow } from './delivery-log';
import { type ReturnRequestItem } from './return-request';

export type InvoiceType = 'product' | 'service';
export type InvoiceStatus = 'paid' | 'partially_paid' | 'due' | 'cancelled' | 'returned';
/** حالة موعد التسليم مقارنةً باليوم — تُحسب على الخادم (DeliveryStatusEnum). */
export type DeliveryStatus = 'delivered' | 'overdue' | 'today' | 'upcoming';

export interface InvoiceLine {
    name: string;
    /** Free-text detail typed at the POS; service lines only. */
    notes: string | null;
    sku: string | null;
    /** الكمية المحاسَب عليها — مساحة بالمتر المربع لسطرٍ مسعّر بالمساحة */
    qty: number;
    unitPrice: number;
    /** ما يقيسه السعر أعلاه: 'sqm' سعر متر مربع، و'linear' سعر متر طولي، و null سعر وحدة/قطعة */
    unitPriceBasis?: 'sqm' | 'linear' | null;
    widthCm: number | null;
    heightCm: number | null;
    /** عدد القطع لسطر المنتج المسعّر بالمتر — الكمية أعلاه مساحتها الإجمالية */
    pieces: number | null;
    discountPct: number;
    subtotal: number;
    /** عمولة الموظف عن هذا السطر — رقمٌ داخلي، null لمن لا يملك رؤيته ولكل ورقة طباعة */
    commissionAmount: number | null;
    /** تكلفة الخامة للوحدة وإجمالها × الكمية — داخلية كذلك (تاسك 94)، خدمات فقط */
    materialsCost: number | null;
    materialsTotal: number | null;
    /** شريحة العمولة المطبَّقة على السطر (M15) */
    tierApplied: number | null;
    /** تاسك 251: أصحاب العمولة على السطر، كلٌّ بعمولته */
    lineAgents: { name: string | null; amount: number }[];
}

export interface InvoiceBranch {
    name: string | null;
    phone: string | null;
    address: string | null;
    commercialRegNo: string | null;
    taxNumber: string | null;
    logoUrl: string | null;
}

export interface InvoiceRefund {
    id: number;
    amount: number;
    reason: string;
    stockReversed: boolean;
    paymentMethodName: string | null;
    userName: string | null;
    createdAt: string | null;
    /** تعديله أو التراجع عنه — مدير النظام ومدير الفرع */
    canRevise: boolean;
    paymentMethodId: number | null;
    hasReceipt: boolean;
}

/** دفعة واحدة على الفاتورة — عربون أو دفعة لاحقة. */
export interface InvoicePayment {
    id: number;
    amount: number;
    paidAt: string | null;
    paymentMethod: string | null;
    paymentMethodId: number | null;
    recordedByName: string | null;
    notes: string | null;
    /** إيصالات هذه الدفعة بروابطها المحميّة (تاسك 229) */
    receipts: ReceiptFile[];
}

/** تغييرٌ واحد لطريقة الدفع — على الفاتورة أو على دفعةٍ منها (تاسك 99). */
export interface PaymentMethodChange {
    id: number;
    old: string | null;
    new: string | null;
    isPayment: boolean;
    byName: string | null;
    at: string | null;
}

/** رسالة في المحادثة الداخلية لفاتورة الخدمات (تاسك 100) — لا تصل أي ورقة للعميل. */
export interface InvoiceMessage {
    id: number;
    /** null = ملاحظة التاسك 95 المُرحَّلة */
    authorId: number | null;
    authorName: string;
    authorRole: string | null;
    /** null للمحذوفة — تبقى في الخيط بلا نصّها */
    body: string | null;
    /** تاسك 208 — اسم من أُرسلت إليه الرسالة الخاصة، null = للجميع */
    privateTo: string | null;
    createdAt: string | null;
    /** جديدة على هذا الناظر منذ آخر زيارة */
    isNew: boolean;
    /** قرأها أحدٌ غير مرسلها */
    isRead: boolean;
    actionedAt: string | null;
    actionedByName: string | null;
    editedAt: string | null;
    deletedAt: string | null;
    deletedByName: string | null;
    attachments: { id: number; name: string; url: string; isImage: boolean }[];
    canMarkActioned: boolean;
}

/** تاسك 209 — صفٌّ في قائمة الملاحظات وحدها. */
/** تاسك 223 — صفٌّ لكل فاتورة: آخر رسالة فيها وعددها. */
export interface InvoiceMessageRow {
    invoiceId: number;
    invoiceNumber: string | null;
    authorName: string;
    body: string | null;
    /** اسم من أُرسلت إليه الخاصة، null = للجميع */
    privateTo: string | null;
    createdAt: string | null;
    messageCount: number;
    unreadCount: number;
    /** تاسك 221 */
    closedAt: string | null;
    canClose: boolean;
}

export interface InvoiceThread {
    messages: InvoiceMessage[];
    closedAt: string | null;
    closedByName: string | null;
    canPost: boolean;
    canModerate: boolean;
    /** `role:accountant` / `role:branch-admin` / `user:{id}` */
    mentionables: { token: string; label: string }[];
}

export interface InvoiceAgent {
    name: string | null;
    mode: 'discount' | 'rebate';
    rebate: number;
    lineCommission: number;
    discount: number;
    isRebatePaid: boolean;
}

export interface Invoice {
    id: number;
    type: InvoiceType;
    typeLabel: string;
    invoiceNumber: string;
    createdAt: string | null;
    paidAt: string | null;
    status: InvoiceStatus;
    statusLabel: string;
    /** ملاحظة داخلية — فواتير المنتجات وحدها؛ الخدمات صارت محادثة (تاسك 100). null لمن لا يملك رؤيتها ولكل ورقة طباعة */
    internalNotes: string | null;
    /** تاسك 112 — المصروفات المربوطة؛ فارغة في الطباعة ولمن لا يديرها إلا الموظف صاحب الفاتورة (تاسك 254) */
    linkedExpenses: {
        id: number;
        categoryName: string | null;
        total: number;
        /** تاسك 187 — حصّة هذه الفاتورة من المصروف (= total حين لا توزيع) */
        amount: number;
        date: string;
        paidFromLabel: string;
        attachments: { id: number; name: string; url: string }[];
        /** تاسك 157 — طلب موظفٍ لم يقبله المحاسب: يُعرض ولا يدخل المجموع. */
        pendingRequest: boolean;
        /** تاسك 224 */
        canApprove: boolean;
        /** تاسك 256 */
        canUnapprove: boolean;
    }[];
    canEditInternalNotes: boolean;
    /** Why a reviewer rejected the invoice — service invoices only. */
    cancellationReason: string | null;
    cancelledByName: string | null;
    cancelledAt: string | null;
    /** تاسك 225 — سبب الاسترجاع (فواتير الخدمات). */
    returnReason: string | null;
    /** موعد تسليم العمل للعميل — فواتير الخدمات فقط */
    deliveryAt: string | null;
    deliveryStatus: DeliveryStatus | null;
    /** ختم تسليم العمل الفعلي ومَن سلّمه (تاسك 31) */
    deliveredAt: string | null;
    deliveredByName: string | null;
    canDeliver: boolean;
    subtotal: number;
    tierDiscountPct: number;
    tierDiscountAmount: number;
    couponDiscount: number;
    agentDiscount: number;
    agents: InvoiceAgent[];
    pointsRedeemed: number;
    pointsDiscount: number;
    /** خصمٌ إضافي بعد البيع (عند التحصيل) — ApplyInvoiceDiscountAction. */
    manualDiscount: number;
    vatPct: number;
    vatAmount: number;
    totalAmount: number;
    /** تاسك 93 — التوصيل. null على فواتير المنتجات وعلى فاتورة خدمات بلا توصيل (تاسك 109). */
    shippingFee: number | null;
    /** أسماء سائقي الطلبات مضمومةً بـ«، » لسطر «التوصيل» في الإجماليات. */
    shippingProviderName: string | null;
    /** تاسك 109، 170 — طلبات التوصيل لبطاقة «التفاصيل»؛ فارغةٌ حيث shippingFee null. */
    shipments: {
        id: number;
        providerName: string | null;
        providerPhone: string | null;
        zoneName: string | null;
        distanceKm: number | null;
        address: string | null;
        fee: number;
        /** تاسك 190 — تسوية أجر السائق؛ تصل لمن يسوّي وحده (settleForm) */
        settlement: DeliveryLogRow['settlement'];
    }[];
    /** توصيلٌ طُلب بعد اعتماد الفاتورة ولم يعتمده المحاسب — خارج الإجمالي. */
    pendingShipments: {
        id: number;
        providerName: string | null;
        zoneName: string | null;
        address: string | null;
        fee: number;
        requestedByName: string | null;
        requestedAt: string | null;
    }[];
    canRequestShipment: boolean;
    canApproveShipment: boolean;
    employeeCommission: number | null;
    /** المساعدون في فاتورة الخدمة — عمولة كلٍّ منهم على حصّته */
    helpers: {
        name: string | null;
        serviceName: string;
        /** حصّته: نسبةٌ من صافي الفاتورة أو مبلغٌ ثابت شاملاً الضريبة؛ shareNet أساس عمولته. */
        shareType: 'amount' | 'percentage';
        shareValue: number;
        shareNet: number;
        /** null لغير المساعد نفسه والمديرَين */
        commissionPct: number | null;
        commission: number | null;
    }[];
    /** الموظف صاحب الفاتورة — مَن أنشأها، لا مَن يطبعها */
    userName: string | null;
    customerName: string | null;
    customerPhone: string | null;
    customerTaxNumber: string | null;
    /** طريقة الدفع كما تُقرأ: طرق الدفعات إن سُدّدت بدفعات، وإلا طريقة الفاتورة (تاسك 99) */
    paymentMethod: string | null;
    /** طريقة الفاتورة نفسها — هي ما يحرس الاعتماد */
    paymentMethodId: number | null;
    /** ملاحظات على مستوى الفاتورة كاملة — تختلف عن ملاحظات السطر */
    notes: string | null;
    receipts: ReceiptFile[];
    lines: InvoiceLine[];
    refundedTotal: number;
    refundableRemaining: number;
    isFullyRefunded: boolean;
    /** ما حُصِّل من الفاتورة فعلاً (مجموع الدفعات، أو الإجمالي إن سُدِّدت عند البيع) */
    paidAmount: number;
    /** المتبقي على العميل */
    paymentRemaining: number;
    /** ما يُحسب عليه الخصم الإضافي بالنسبة — الإجمالي قبله، بلا التوصيل. */
    discountBase: number;
    /** تاسك 182: أقلّ دفعة جزئية مقبولة، أو null حين يُقبل أيّ مبلغ. */
    minPayment: number | null;
    canRecordPayment: boolean;
    canDiscount: boolean;
    payments?: InvoicePayment[];
    canRefund: boolean;
    canApprovePayment: boolean;
    /** رقم عرض السعر الذي حُوِّلت منه الفاتورة، إن وُجد */
    quotationNumber: string | null;
    canEdit: boolean;
    /** المحاسب لا يعدّل الخدمات ولا الأسعار — يبقى له هذان على فاتورة الموظف */
    canEditCustomer: boolean;
    canEditPaymentMethod: boolean;
    /** تعديل طريقة كل دفعة — لفاتورةٍ سُدّدت بدفعات (تاسك 99) */
    canEditPaymentRows: boolean;
    canReturn: boolean;
    /** تاسك 135 — آخر طلب استرجاع للموظف على الفاتورة (تاسك 185: يُعتمد منها) */
    returnRequest: ReturnRequestItem | null;
    refunds?: InvoiceRefund[];
    branch: InvoiceBranch;
}

export interface InvoiceListItem {
    id: number;
    type: InvoiceType;
    typeLabel: string;
    serviceNames: string[];
    invoiceNumber: string;
    totalAmount: number;
    /** ما حُصِّل من الفاتورة، والمتبقي على العميل (صفر للملغاة والمرتجعة) */
    paidAmount: number;
    remainingAmount: number;
    /** مجموع ما استُرجع من الفاتورة — أكبر من صفر مع حالة غير «مرتجع» يعني مرتجعاً جزئياً */
    refundedAmount: number;
    /** تاسك 173: مجموع تكلفة الخامات — للمراجعين وحدهم، null لفواتير المنتجات */
    materialsTotal?: number | null;
    hasPendingReturnRequest: boolean;
    status: InvoiceStatus;
    statusLabel: string;
    /** Why a reviewer rejected the invoice — service invoices only. */
    cancellationReason: string | null;
    customerId: number | null;
    customerName: string | null;
    customerPhone: string | null;
    customerTaxNumber: string | null;
    employeeName: string | null;
    /** Super-admins only — omitted from the payload for every other role. */
    branchName?: string | null;
    createdAt: string;
    /** موعد تسليم العمل للعميل — فواتير الخدمات فقط */
    deliveryAt: string | null;
    deliveryStatus: DeliveryStatus | null;
    /** ختم تسليم العمل الفعلي (تاسك 31) */
    deliveredAt: string | null;
    canDeliver: boolean;
    canEdit: boolean;
    canReturn: boolean;
    /** Owner of an invoice that is already returned — the control shows, disabled. */
    returnLocked: boolean;
    canEditCustomer: boolean;
    /** طريقة دفع الفاتورة، أو null إن لم تُحدَّد بعد */
    paymentMethodName: string | null;
    /** هل يملك المستخدم اعتماد هذه الفاتورة من صفّ القائمة (خدمات، غير مسددة، مراجع) */
    canApprove: boolean;
    /** ما ينقصها قبل الاعتماد: 'method' طريقة دفع، 'receipt' إيصال تحويل، أو null */
    approveBlockedReason: 'method' | 'receipt' | null;
    /** رسائل المحادثة الداخلية غير المقروءة (تاسك 100) — صفر للمنتجات */
    unreadMessages: number;
}

export interface PaginatedInvoice {
    data: InvoiceListItem[];
    links: Record<string, string | null>;
    meta: Record<string, unknown>;
}

export interface InvoiceFilters {
    search?: string;
    type?: string;
    status?: string;
    date_from?: string;
    date_to?: string;
    /** تاسك 114 — HH:mm، ساعاتٌ من كل يوم في المدى */
    time_from?: string;
    time_to?: string;
    branch_id?: string;
    /** 'today' | 'overdue' | 'delivered' — تصفية حسب موعد التسليم */
    delivery?: string;
    /** منشئ الفاتورة */
    user_id?: string;
    payment_method_id?: string;
    /** معرّف branch_services — تصفية بالخدمة تُقصي فواتير المنتجات */
    branch_service_id?: string;
    /** تاسك 196 — '1': فواتير عليها طلب توصيل بانتظار الاعتماد */
    pending_shipments?: string;
    /** تاسك 207 — 'any': فواتير عليها ملاحظات داخلية */
    messages?: string;
}
