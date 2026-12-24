import type { EnumOption } from '.';

export type { EnumOption };

export interface EmployeeOption {
    id: number;
    name: string;
    branchName?: string | null;
}

export interface IncentiveTier {
    threshold: number;
    value: number;
    /** مكافأة هذه الشريحة بالريال. */
    bonus: number;
    /** تاسك 214: بلغها المحقَّق الآن. */
    reached: boolean;
    paidAt: string | null;
    paidBy: string | null;
}

export interface IncentivePlan {
    id: number;
    userId: number;
    userName: string | null;
    branchId: number;
    branchName?: string | null;
    periodMonth: number;
    periodYear: number;
    periodLabel: string;
    targetAmount: number;
    bonusType: string;
    bonusTypeLabel: string;
    bonusValue: number;
    achievedAmount: number;
    progressPct: number;
    bonusAmount: number;
    /** تاسك 230: مكافأة أعلى شريحة مبلوغة − ما صُرف للخطة. */
    payableNow: number;
    /** تاسك 283: ما يُخصم من هذا الصرف (فرق مكافآتٍ سابقة عُدِّل مرتجعها بعد صرفها). */
    carryDeduction: number;
    /** ما على هذه الخطة ليُخصم من مكافأةٍ تالية. */
    carryDue: number;
    /** ما سُوّي: موجبٌ خُصم من هذه الخطة، سالبٌ استُوفي عنها. */
    carrySettled: number;
    status: string;
    statusLabel: string;
    isTargetMet: boolean;
    /** تاسك 105: الشرائح مرتّبة بالعتبة — أدناها هي targetAmount/bonusValue. */
    tiers: IncentiveTier[];
    /** رقم أعلى شريحة مبلوغة (من 1)، أو null. */
    reachedTier: number | null;
    nextTier: { number: number; threshold: number; remaining: number } | null;
    notes: string | null;
    paidAmount: number | null;
    paidAt: string | null;
    paidBy: string | null;
}

export interface PaginatedIncentivePlan {
    data: IncentivePlan[];
    links: Record<string, string | null>;
    meta: Record<string, unknown>;
}

/** تاسك 74: حسم مطبَّق على موظف — بند مستقل بجانب الحوافز لا يمسّ عمولةً ولا مكافأة. */
export type DeductionReasonOption = EnumOption;

export interface EmployeeDeduction {
    id: number;
    userId: number;
    userName: string | null;
    branchId: number;
    branchName?: string | null;
    amount: number;
    reason: string;
    reasonLabel: string;
    reasonNote: string | null;
    /** السبب كما يُقرأ: التسمية، ونصّ «أخرى» ملحقاً بها. */
    reasonText: string;
    deductedBy: string | null;
    deductedAt: string | null;
    /** تاسك 126: الخام (Y-m-d) لخانة التاريخ في نافذة التعديل. */
    deductedAtDate: string | null;
    notes: string | null;
    history: DeductionHistoryEntry[];
}

/** تاسك 126: تعديلٌ واحد على قيد حسم — سطرٌ لكل حقلٍ تغيّر، مقروءاً من الخادم. */
export interface DeductionHistoryEntry {
    id: number;
    byName: string | null;
    at: string;
    changes: { label: string; old: string; new: string }[];
}

export interface PaginatedEmployeeDeduction {
    data: EmployeeDeduction[];
    links: Record<string, string | null>;
    meta: Record<string, unknown>;
}
