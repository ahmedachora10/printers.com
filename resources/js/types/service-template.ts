import { type BranchService } from './branch-service';

export interface ServiceTemplate {
    id: number;
    name: string;
    description: string | null;
    /** The manual display order (Task 82) */
    sortOrder: number;
    isActive: boolean;
    /** The name of the branch owning a private service, or null for a general one (Task 45) */
    ownerBranchName?: string | null;
    branches?: BranchService[];
    createdAt: string;
    updatedAt: string;
}

export interface ServiceTemplateFormData {
    name: string;
    description: string;
    is_active: boolean;
    [key: string]: string | boolean;
}

export interface PaginatedServiceTemplate {
    data: ServiceTemplate[];
    links: Record<string, string | null>;
    meta: Record<string, unknown>;
}
