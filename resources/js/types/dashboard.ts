import type { InvoiceStatus } from './invoice';

export interface DashboardKpis {
    todaySales: number | null;
    monthSales: number | null;
    outstandingDue: number | null;
    pendingCommissions: number | null;
    lowStockCount: number | null;
}

export interface DashboardTrendPoint {
    date: string;
    product: number;
    service: number;
}

export interface DashboardSalesByType {
    product: number;
    service: number;
}

export interface DashboardPaymentMethod {
    name: string;
    total: number;
}

export interface DashboardTopService {
    name: string;
    count: number;
    total: number;
}

export interface DashboardIncentive {
    target: number;
    achieved: number;
    pct: number;
    bonus: number;
    status: string;
}

/**
 * What was deducted from the employee: the current month's deductions, their total, and the last
 * reason they were deducted for.
 */
export interface DashboardDeductions {
    monthTotal: number;
    monthCount: number;
    total: number;
    lastReason: string | null;
    lastDate: string | null;
}

export interface DashboardRecentInvoice {
    id: number;
    type: 'product' | 'service';
    invoiceNumber: string;
    customerName: string | null;
    total: number;
    // The invoice statuses' own union, not a copy of it: any new case in InvoiceStatusEnum breaks
    // the build here instead of the page failing at runtime.
    status: InvoiceStatus;
    createdAt: string | null;
}

export interface DashboardScope {
    isSuper: boolean;
    isEmployee: boolean;
    userName: string;
    trendDays: number;
}
