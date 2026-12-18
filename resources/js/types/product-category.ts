import { type BranchScoped } from '@/components/branch-scope-field';

/** تاسك 237: branches فارغة = فئة عامة يراها كل فرع. */
export interface ProductCategory extends BranchScoped {
    id: number;
    name: string;
    isActive: boolean;
    /** تاسك 262(ب): الفروع التي أُوقفت فيها — لا تُعرض عند إضافة منتج جديد فيها */
    stoppedBranchIds?: number[];
    canEdit: boolean;
}

export interface PaginatedProductCategory {
    data: ProductCategory[];
    links: Record<string, string | null>;
    meta: Record<string, unknown>;
}
