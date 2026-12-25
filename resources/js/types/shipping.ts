/** Task 93 — the delivery screen's types: providers and zones. */

import type { EnumOption } from '.';

export type DeliveryProviderType = 'driver' | 'company';
export type DeliveryZoneType = 'area' | 'distance';

export type { EnumOption };

export interface DeliveryProvider {
    id: number;
    name: string;
    type: EnumOption<DeliveryProviderType>;
    phone: string | null;
    notes: string | null;
    isActive: boolean;
    branchId: number;
    branchName?: string | null;
    canEdit: boolean;
}

export interface DeliveryZone {
    id: number;
    name: string;
    type: EnumOption<DeliveryZoneType>;
    /** The two bounds in kilometers — both null on a district row. */
    fromKm: number | null;
    /** null on the open "more than X" zone. */
    toKm: number | null;
    /** "0 – 5 km" or "more than 20 km" — derived on the server, and null for a district row. */
    rangeLabel: string | null;
    /** Includes VAT like every price in the system (Task 37). */
    price: number;
    sortOrder: number;
    isActive: boolean;
    branchId: number;
    branchName?: string | null;
    canEdit: boolean;
}

export interface ShippingBranchOption {
    id: number;
    name: string;
}
