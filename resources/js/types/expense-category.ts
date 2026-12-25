import { type BranchScoped } from '@/components/branch-scope-field';

/** Task 238: empty branches = a general category every branch sees. */
export interface ExpenseCategory extends BranchScoped {
    id: number;
    name: string;
    isActive: boolean;
    canEdit: boolean;
}

export interface PaginatedExpenseCategory {
    data: ExpenseCategory[];
    links: Record<string, string | null>;
    meta: Record<string, unknown>;
}
