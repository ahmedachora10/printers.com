import { type BranchScoped } from '@/components/branch-scope-field';

/** Task 237: empty branches = a general category every branch sees. */
export interface ProductCategory extends BranchScoped {
    id: number;
    name: string;
    isActive: boolean;
    /** Task 262(b): the branches it was stopped in — not offered when adding a new product there */
    stoppedBranchIds?: number[];
    canEdit: boolean;
}

export interface PaginatedProductCategory {
    data: ProductCategory[];
    links: Record<string, string | null>;
    meta: Record<string, unknown>;
}
