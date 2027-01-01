export interface PosProduct {
    id: number;
    name: string;
    sku: string;
    barcode: string | null;
    /** Task 291: the first picture of the product's card — null without one */
    imageUrl: string | null;
    /** The piece price, or the square meter price for a product priced by area */
    sellingPrice: number;
    /** Task 241: price tiers by quantity */
    priceTiers: PriceTier[];
    currentStock: number;
    /** Task 276: reserved for the branch's unsettled service invoices — a warning, not a block */
    reservedStock: number;
    unitName: string | null;
    /**
     * A product sold and deducted from stock by the piece, the square meter (Task 51) or the linear
     * meter
     */
    pricingType: ServicePricingType;
}

// The pricing type comes from the branch services file — a single definition, not two copies that
// drift apart (Task 80).
export type { ServicePricingType } from './branch-service';
import { type LineUnitPriceBasis, type PriceTier } from '@/lib/invoice';
import { type ServicePricingType } from './branch-service';

/** How a line's commission-owner (agent) share is computed. */
export type LineAgentCommissionType = 'percentage' | 'fixed' | 'per_sqm';

export interface PosService {
    id: number;
    name: string;
    baseCommissionPct: number;
    /**
     * The employee's commission is a fixed amount per unit instead of a percentage — null =
     * percentage
     */
    commissionFixed?: number | null;
    maxDiscountPct: number;
    /**
     * The selling price cap for the employee — null means the price is open. For an m² service it
     * is the meter price cap.
     */
    maxSellingPrice: number | null;
    /**
     * The selling price floor for the employee — null means no floor. For an m² service it is the
     * meter price floor.
     */
    minSellingPrice: number | null;
    pricingType: ServicePricingType;
    pricePerSqm: number;
    /** Task 241: price tiers by quantity */
    priceTiers: PriceTier[];
    /**
     * A product sold as a service — its line starts at the product's selling price (pricePerSqm),
     * not zero
     */
    productId: number | null;
    /** Task 288: the product's codes, for the search — null for an ordinary service */
    sku: string | null;
    barcode: string | null;
    /** The product's category name in stock — the "products as a service" cards are grouped by it */
    productCategory: string | null;
    /**
     * Task 281: the first image of the product's card — shown in the invoice line and enlarged on
     * click
     */
    imageUrl: string | null;
    /** Task 282: the product card's balance in the other linked branches — quantities only */
    otherBranchesStock: { branchName: string; stock: number }[];
    agentCommissionPerSqm: number;
    /** Task 153: the agent's set commission for this service, by agent id — locked for the employee */
    agentTerms: Record<number, { type: LineAgentCommissionType; value: number }>;
    /** ready-made detail phrases set by the branch admin for this service */
    noteExamples: string[];
    /** A service this employee raised to the top of their list (Task 76) */
    isFavorite: boolean;
    /** Whether the service has materials, and their default cost per unit */
    hasMaterials: boolean;
    materialsCost: number;
    /** The cost comes off the employee's commission base — off for a product paid on the full sale */
    deductMaterials: boolean;
    /**
     * A zero materials cost on a service that has materials = the employee types it for each
     * invoice (Task 77)
     */
    materialsCostIsOpen: boolean;
    /**
     * The stock materials the service consumes, with what was available of each when the screen was
     * opened
     */
    materials: ServiceMaterialOption[];
}

/** A stock material on a service, as it reaches the POS to warn of a low balance. */
export interface ServiceMaterialOption {
    productId: number;
    name: string;
    unitName: string | null;
    qtyPerUnit: number;
    wastePct: number;
    /** A balance snapshot from when the screen was opened — advisory; the real check is at approval */
    availableStock: number;
    /** Task 276: what the branch's unsettled invoices reserve of the balance above */
    reservedStock: number;
}

export interface ServiceCartLine {
    key: string;
    /** null for a manual line whose service has not been picked yet */
    branchServiceId: number | null;
    name: string;
    /** free-text detail printed under the service name on the invoice */
    notes: string;
    /** placeholder hints for `notes`, carried over from the picked service */
    noteExamples: string[];
    unitPrice: number;
    qty: number;
    discountPct: number;
    maxDiscountPct: number;
    /**
     * The selling price cap for the employee — null means the price is open. For an m² service it
     * is the meter price cap.
     */
    maxSellingPrice: number | null;
    /**
     * The selling price floor for the employee — null means no floor. For an m² service it is the
     * meter price floor.
     */
    minSellingPrice: number | null;
    baseCommissionPct: number;
    /**
     * The employee's commission is a fixed amount per unit instead of a percentage — null =
     * percentage
     */
    commissionFixed?: number | null;
    /**
     * The materials cost for this line — internal, deducted from the employee's commission base
     * only
     */
    hasMaterials: boolean;
    /** The per-unit amount; multiplied by the quantity */
    materialsCost: number;
    /** The cost comes off the employee's commission base — off for a product paid on the full sale */
    deductMaterials: boolean;
    /**
     * A service whose cost is set at sale time, so the field is opened to the employee on this line
     * (Task 77)
     */
    materialsCostIsOpen: boolean;
    /** The stock materials the line will consume — for the warning alone, not sent to the server */
    materials: ServiceMaterialOption[];
    isManual: boolean;
    pricingType: ServicePricingType;
    pricePerSqm: number;
    /** Task 241: the service's tiers — they fill the price and its two limits by the line's units */
    priceTiers: PriceTier[];
    /**
     * The price is from the tier (recomputed with the quantity and dimensions); false once the
     * cashier types it
     */
    tierPriced: boolean;
    agentCommissionPerSqm: number;
    widthCm: number | null;
    heightCm: number | null;
    /** Task 251: the line's commission owners (optional), each with their terms */
    agents: LineAgentEntry[];
}

/** A commission owner on a service line: the agent, their commission's type and its value. */
export interface LineAgentEntry {
    agentId: number;
    type: LineAgentCommissionType;
    value: number;
}

export interface PosCustomer {
    id: number;
    /**
     * One of the POS branch's customers? false: found by mobile in another branch, so filled in as
     * a walk-in and linked on save
     */
    linked: boolean;
    fullName: string;
    phone: string;
    taxNumber: string | null;
    agentId: number | null;
    pointsBalance: number;
    /**
     * What is reserved on this customer's not-yet-approved invoices — its points were not deducted
     * from them yet
     */
    reservedPoints: number;
    /** pointsBalance − reservedPoints: what can actually be redeemed on a new invoice */
    availablePoints: number;
    tier: string;
    tierLabel: string;
    tierDiscountPct: number;
    loyaltyEligible: boolean;
    /**
     * The customer's address book (Task 93) — travels with the card, so there is no second trip to
     * fetch it
     */
    addresses: PosCustomerAddress[];
}

/** A saved address in the customer's book, carrying its delivery zone (Task 93). */
export interface PosCustomerAddress {
    id: number;
    label: string | null;
    address: string;
    locationUrl: string | null;
    /** "Office — King Fahd Road" — what the picker shows */
    displayLabel: string;
    /** Choosing the address fills the zone and its price without guessing a distance */
    deliveryZoneId: number | null;
    isDefault: boolean;
}

/** A delivery provider available in the branch. */
export interface PosShippingProvider {
    id: number;
    name: string;
    typeLabel: string;
}

/** A delivery price zone: a named district or a range in kilometers. */
export interface PosShippingZone {
    id: number;
    name: string;
    type: 'area' | 'distance';
    fromKm: number | null;
    toKm: number | null;
    rangeLabel: string | null;
    /** Includes VAT like every price in the system (Task 37) */
    price: number;
}

export interface PosLoyalty {
    active: boolean;
    redemptionRate: number;
    minRedemptionPoints: number;
}

export type AgentDiscountMode = 'discount' | 'rebate';
export type AgentDiscountType = 'percentage' | 'fixed';

export interface PosAgent {
    id: number;
    name: string;
    discountMode: AgentDiscountMode | null;
    discountType: AgentDiscountType;
    rate: number;
    /**
     * Task 69: the line's materials cost is subtracted from their commission base before applying
     * the percentage — as in the employee's commission. It has no effect on a fixed-amount
     * commission or a per-meter one.
     */
    deductMaterials: boolean;
}

export interface PosPaymentMethod {
    id: number;
    name: string;
    requiresAttachment: boolean;
}

/** A DUE service invoice seeded into the POS form for its owner to re-edit. */
export interface EditServiceInvoiceLine {
    branchServiceId: number;
    name: string;
    notes: string | null;
    noteExamples: string[];
    qty: number;
    unitPrice: number;
    discountPct: number;
    maxDiscountPct: number;
    /**
     * The selling price cap for the employee — null means the price is open. For an m² service it
     * is the meter price cap.
     */
    maxSellingPrice: number | null;
    /**
     * The selling price floor for the employee — null means no floor. For an m² service it is the
     * meter price floor.
     */
    minSellingPrice: number | null;
    baseCommissionPct: number;
    /**
     * The employee's commission is a fixed amount per unit instead of a percentage — null =
     * percentage
     */
    commissionFixed?: number | null;
    /** The materials snapshot saved on the line — not the service's default value */
    hasMaterials: boolean;
    materialsCost: number;
    /** The cost comes off the employee's commission base — off for a product paid on the full sale */
    deductMaterials: boolean;
    /** The line's service has its cost set at sale time (Task 77) */
    materialsCostIsOpen: boolean;
    pricingType: ServicePricingType;
    pricePerSqm: number;
    priceTiers?: PriceTier[];
    agentCommissionPerSqm: number;
    widthCm: number | null;
    heightCm: number | null;
    agents: LineAgentEntry[];
}

/** A quotation opened on the POS screen: edited (edit), or converted to a new invoice (convert). */
export interface PosQuotation {
    /** null for a new quotation not saved yet */
    id: number | null;
    number: string | null;
    mode: 'edit' | 'convert';
}

export interface EditServiceInvoice {
    /** null when the screen is seeded from a quotation rather than a saved invoice */
    id: number | null;
    invoiceNumber: string;
    /**
     * The invoice's employee — shown by the banner when a reviewer opens it rather than its owner
     * (Task 70)
     */
    employeeName: string | null;
    /** Is the actor the invoice's owner? */
    isOwn: boolean;
    /** Its status — editing does not change it */
    statusLabel: string;
    customer: PosCustomer | null;
    agentIds: number[];
    coupon: { code: string; type: 'percentage' | 'fixed'; value: number } | null;
    pointsRedeemed: number;
    manualDiscount: number;
    paymentMethodId: number | null;
    hasReceipt: boolean;
    /** Notes at the level of the whole invoice — different from the line's notes */
    notes: string | null;
    /**
     * No longer returned to the edit screen (Task 100): what is typed in the field is a new message
     * in the thread
     */
    internalNotes?: string | null;
    /** The work's delivery date in "YYYY-MM-DD HH:MM" format as the picker reads it */
    deliveryAt: string | null;
    /** The deliveries as saved (Tasks 93, 170) — delivery is not the work's delivery date above */
    shipments: EditServiceInvoiceShipment[];
    helpers: InvoiceHelper[];
    lines: EditServiceInvoiceLine[];
}

/**
 * An employee who helped with the invoice: their share is an amount in SAR including VAT or a
 * percentage of the total.
 */
export interface InvoiceHelper {
    userId: number;
    branchServiceId: number;
    shareType: 'amount' | 'percentage';
    shareValue: number;
}

/**
 * Task 170 — a saved delivery; `id` is sent back on save so its driver's settlement stays linked to
 * it.
 */
export interface EditServiceInvoiceShipment {
    /** null for a delivery coming from a quotation — it is created with the invoice */
    id: number | null;
    providerId: number | null;
    zoneId: number | null;
    fee: number;
    distanceKm: number | null;
    customerAddressId: number | null;
    address: string | null;
}

/** A product invoice reopened by the branch manager or super admin for editing. */
export interface EditProductInvoice {
    /** null when the screen is seeded from a quotation rather than a saved invoice */
    id: number | null;
    invoiceNumber: string;
    customer: PosCustomer | null;
    agentId: number | null;
    coupon: { code: string; type: 'percentage' | 'fixed'; value: number } | null;
    pointsRedeemed: number;
    manualDiscount: number;
    paymentMethodId: number | null;
    hasReceipt: boolean;
    notes: string | null;
    internalNotes: string | null;
    lines: CartLine[];
}

export interface CartLine {
    key: string;
    productId: number | null;
    name: string;
    sku: string;
    /** The unit price — the square meter price for a line of a product priced by area */
    unitPrice: number;
    /** The billed quantity: the piece count, or the area in square meters for a meter line */
    qty: number;
    discountPct: number;
    /** null for manual lines (no stock cap) */
    maxStock: number | null;
    unitName: string | null;
    isManual: boolean;
    /**
     * A line of a product priced by the meter — its quantity is derived from the dimensions (square
     * has two, and linear has a length in widthCm) × the piece count
     */
    pricingType: ServicePricingType;
    widthCm: number | null;
    heightCm: number | null;
    /** The piece count at these dimensions — for a square meter line alone */
    pieces: number;
    /**
     * Task 241: the price is from the quantity's tier (recomputed with the quantity); absent/false
     * once the cashier types it
     */
    tierPriced?: boolean;
}

export interface PosInvoiceLine {
    name: string;
    notes?: string | null;
    sku: string | null;
    qty: number;
    unitPrice: number;
    /** What the price above measures: a square or linear meter price, and null a unit/piece price */
    unitPriceBasis?: LineUnitPriceBasis;
    widthCm?: number | null;
    heightCm?: number | null;
    /**
     * The piece count of a line of a product priced by the meter — the quantity above is its total
     * area
     */
    pieces?: number | null;
    discountPct: number;
    subtotal: number;
}

export interface PosInvoice {
    invoiceNumber: string;
    createdAt: string | null;
    status: string;
    statusLabel: string;
    subtotal: number;
    tierDiscountAmount: number;
    couponDiscount: number;
    agentDiscount: number;
    pointsDiscount: number;
    /** An extra discount after the sale (at collection) — ApplyInvoiceDiscountAction. */
    manualDiscount: number;
    vatPct: number;
    vatAmount: number;
    totalAmount: number;
    /**
     * The delivery fee including VAT (Task 93). Optional because the product receipt shares this
     * type and has no shipping.
     */
    shippingFee?: number | null;
    /**
     * The deposit and what the customer still owes — printed below the total whenever a payment was
     * received
     */
    hasPayments: boolean;
    paidAmount: number;
    paymentRemaining: number;
    /** The employee owning the invoice — whoever created it, not whoever prints it */
    userName: string | null;
    customerName: string | null;
    customerPhone: string | null;
    /** Tells a tax invoice (B2B) from a simplified one (B2C) on the print sheet */
    customerTaxNumber: string | null;
    paymentMethod: string | null;
    /** Notes at the level of the whole invoice — printed below the items table */
    notes: string | null;
    /** The date the work is due to the customer — printed with the invoice data */
    deliveryAt?: string | null;
    lines: PosInvoiceLine[];
}

export interface PosBranch {
    name: string | null;
    phone: string | null;
    address: string | null;
    commercialRegNo: string | null;
    taxNumber: string | null;
    /** The branch logo as printed at the top of the receipt — null if the branch uploaded no logo */
    logoUrl: string | null;
}
