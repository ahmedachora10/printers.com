import { LucideIcon } from 'lucide-react';
import { type SubscriptionState } from './branch';
import { type NotificationsShared } from './notification';

export interface Impersonating {
    active: boolean;
    viewingName: string | null;
}

export interface AuthBranch {
    name: string;
    logoUrl: string | null;
    /** Task 228 — null with no subscription set (and for an agent). */
    subscription: {
        state: SubscriptionState;
        endsAt: string;
        graceUntil: string | null;
        daysLeft: number;
    } | null;
}

export interface Auth {
    user: User;
    role?: string;
    /** The branch this user works out of — null for a super-admin. */
    branch?: AuthBranch | null;
    impersonating?: Impersonating | null;
}

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavGroup {
    title: string;
    items: NavItem[];
}

export interface NavItem {
    title: string;
    url: string;
    icon?: LucideIcon | null;
    isActive?: boolean;
    /**
     * Task 196 — its key in pendingCounts, and the item's destination while something is pending on
     * it (the item itself if absent).
     */
    pending?: { key: string; url?: string };
}

export interface SharedData {
    name: string;
    quote: { message: string; author: string };
    auth: Auth;
    notifications?: NotificationsShared;
    /** Task 196 — the number pending in each queue the user decides on. */
    pendingCounts?: Record<string, number>;
    /**
     * Task 189 — the oldest day the accountant can reach in reports (YYYY-MM-DD); null for others,
     * and absent outside reports.
     */
    reportMinDate?: string | null;
    [key: string]: unknown;
}

export interface User {
    id: number;
    name: string;
    email: string;
    avatar?: string;
    email_verified_at: string | null;
    created_at: string;
    updated_at: string;
    [key: string]: unknown; // This allows for additional properties...
}

export interface Agent {
    id: number;
    name: string;
}   

/** The pagination header accompanying every paginated table coming from BuildsPagedProps. */
export interface PageMeta {
    current_page: number;
    last_page: number;
    total: number;
    per_page: number;
    /** The page range as the server computed it (Task 78) — null on a page without results. */
    from: number | null;
    to: number | null;
}

/** An enum option coming from the server: the stored value and its Arabic label. */
export interface EnumOption<T extends string = string> {
    value: T;
    label: string;
}

/** A paginated table: the current page's rows and its header. */
export interface Paginated<T> {
    data: T[];
    meta: PageMeta;
}
