/** The materials consumption report — quantities are net (outgoing minus returned). */

export interface MaterialsReportTotals {
    netQty: number;
    netCost: number;
    productCount: number;
    invoiceCount: number;
}

export interface MaterialsReportProductRow {
    productId: number;
    name: string;
    unitName: string | null;
    netQty: number;
    netCost: number;
}

export interface MaterialsReportServiceRow {
    /** The display key: a specific service, or the grouped direct sale row */
    sourceKey: string;
    /**
     * null for a direct sale and for movements written before movements were attributed to the
     * service line
     */
    branchServiceId: number | null;
    name: string;
    netQty: number;
    netCost: number;
    invoiceCount: number;
}

export interface MaterialsReportDayRow {
    date: string;
    netQty: number;
    netCost: number;
}

export interface MaterialsReportRow {
    id: number;
    date: string;
    direction: string;
    directionLabel: string;
    productName: string;
    unitName: string | null;
    /** Always positive — the direction is in the adjacent column */
    qty: number;
    unitCost: number;
    /** Signed: positive for outgoing and negative for returned, so the column's sum reads as the net */
    cost: number;
    serviceName: string | null;
    invoiceId: number | null;
    invoiceNumber: string | null;
    branchName: string | null;
    userName: string | null;
}

export interface MaterialsReportFilters {
    from: string | null;
    to: string | null;
    branch: string | null;
    product: string | null;
    service: string | null;
}
