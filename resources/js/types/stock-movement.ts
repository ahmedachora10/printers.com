export type StockMovementType =
    | 'purchase_in'
    | 'sale_out'
    | 'return_in'
    | 'adjustment_in'
    | 'adjustment_out'
    | 'opening_stock'
    | 'transfer_out'
    | 'transfer_in'
    | 'damage_out'
    | 'damage_return';

/** Manual types staff may record from the adjustment modal. */
export const MANUAL_MOVEMENT_TYPES: { value: StockMovementType; label: string }[] = [
    { value: 'opening_stock', label: 'رصيد افتتاحي' },
    { value: 'adjustment_in', label: 'تسوية إضافة' },
    { value: 'adjustment_out', label: 'تسوية خصم' },
    { value: 'damage_out', label: 'تالف / هدر' },
];

export interface StockMovement {
    id: number;
    productId: number;
    productName: string | null;
    sku: string | null;
    type: StockMovementType;
    typeLabel: string;
    qty: number;
    /** Task 271: the product's balance after the movement — and before = after − quantity */
    balanceAfter: number;
    /** The document that wrote it, with its link if it has a page */
    document: { label: string; url: string | null } | null;
    /** Task 313: the other branch of a transfer, null for any other movement */
    transferBranch: string | null;
    unitCost: number | null;
    notes: string | null;
    createdByName: string | null;
    createdAt: string | null;
}

export interface PaginatedStockMovement {
    data: StockMovement[];
    links: Record<string, string | null>;
    meta: Record<string, unknown>;
}
