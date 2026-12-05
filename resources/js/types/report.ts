export interface CommissionReportSummaryRow {
    userId: number;
    userName: string;
    lineCount: number;
    /** تاسك 174: إجمالي الفواتير المعتمدة التي أنشأها الموظف — شاملاً الضريبة، ناقصاً المرتجعات. */
    revenue: number;
    /** دفعات تلك الفواتير بيوم قبضها. */
    collected: number;
    earned: number;
    /** أجوبة العميل (السؤال 5): earned مقسوماً — منتجات + خدمات = earned */
    productEarned: number;
    serviceEarned: number;
    paid: number;
    pending: number;
    /** Agent (مندوب) line-commissions on the approved invoices this employee raised. */
    lineCommission: number;
    /** تكلفة الخامات المخصومة من أساس العمولة على تلك الفواتير — داخلية. */
    materials: number;
}

/** One calendar day of the filtered range — quiet days are present and read zero. */
export interface CommissionReportDayRow {
    date: string;
    lineCount: number;
    earned: number;
    paid: number;
    pending: number;
    lineCommission: number;
    materials: number;
    /** تاسك 133: فواتير معتمدة في يوم أول دفعة — شاملة الضريبة، ناقصاً مرتجعات اليوم. */
    invoiceCount: number;
    revenue: number;
    /** ما حُصِّل في اليوم، وضريبته في `vat`. */
    collected: number;
    vat: number;
    /** revenue − materials − lineCommission (عمولة الموظف لا تُطرح). */
    afterMaterials: number;
}

export interface CommissionReportLine {
    id: number;
    userId: number;
    userName: string;
    invoiceId: number;
    invoiceNumber: string;
    /** تاسك 175: إجمالي الفاتورة — يتكرّر على كل بنودها، فلا يُجمع. */
    invoiceTotal: number;
    /** ما حُصِّل على الفاتورة حتى الآن — يتكرّر مثل `invoiceTotal`، فلا يُجمع. */
    invoiceCollected: number;
    invoiceStatus: 'paid' | 'due' | 'cancelled' | 'returned';
    serviceName: string;
    isProduct: boolean;
    amount: number;
    /** The مندوب's share of this same line — shown beside `amount`, never added to it. */
    lineCommission: number;
    /** تكلفة خامات هذا السطر — خُصمت أصلاً من `amount`، تُعرض للتوضيح. */
    materials: number;
    tierApplied: number | null;
    sourceType: string;
    sourceLabel: string;
    earnedAt: string | null;
    paidAt: string | null;
}

export interface CommissionReportTotals {
    earned: number;
    productEarned: number;
    serviceEarned: number;
    paid: number;
    pending: number;
    lineCommission: number;
    materials: number;
    lineCount: number;
    revenue: number;
    collected: number;
    vat: number;
    invoiceCount: number;
    afterMaterials: number;
    /** afterMaterials − employee commission: بطاقة «إجمالي الإيرادات». */
    netRevenue: number;
}

export interface CommissionReportFilters {
    from: string | null;
    to: string | null;
    employee: string | null;
    branch: string | null;
    status: 'all' | 'paid' | 'pending';
}

/** تقرير الحوافز والخصومات — صفٌّ لكل موظف: ما استُهدف منه وما صُرف له وما حُسم عليه. */
export interface IncentiveReportSummaryRow {
    userId: number;
    userName: string | null;
    branchName: string | null;
    planCount: number;
    target: number;
    achieved: number;
    progressPct: number;
    /** مكافآت الخطط التي بلغت هدفها — مستحقةً كانت أو مصروفة. */
    bonusEarned: number;
    bonusPaid: number;
    deductions: number;
    deductionCount: number;
    /** المصروف ناقص الخصومات — قراءةٌ لا قيد. */
    net: number;
}

export interface IncentiveReportPlanRow {
    id: number;
    userId: number;
    userName: string | null;
    branchName: string | null;
    periodLabel: string;
    target: number;
    achieved: number;
    progressPct: number;
    /** «2 من 3» — null قبل بلوغ أدنى شريحة (تاسك 105). */
    reachedTier: string | null;
    bonusAmount: number;
    bonusPaid: number;
    status: string;
    statusLabel: string;
}

export interface IncentiveReportDeductionRow {
    id: number;
    userId: number;
    userName: string | null;
    branchName: string | null;
    amount: number;
    reasonLabel: string;
    reasonText: string;
    deductedBy: string | null;
    deductedAt: string | null;
    notes: string | null;
}

export interface IncentiveReportReasonRow {
    reason: string;
    reasonLabel: string;
    count: number;
    amount: number;
}

export interface IncentiveReportTotals {
    employeeCount: number;
    planCount: number;
    target: number;
    achieved: number;
    progressPct: number;
    bonusEarned: number;
    bonusPaid: number;
    deductions: number;
    deductionCount: number;
    net: number;
}

export interface IncentiveReportFilters {
    from: string | null;
    to: string | null;
    branch: string | null;
    employee: string | null;
    status: string | null;
}
