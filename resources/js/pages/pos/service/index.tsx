import { noteExamplesPlaceholder } from '@/components/branch-services/note-examples-field';
import InvoiceCustomerFields, { type InvoiceCustomerErrors, type InvoiceCustomerFormData } from '@/components/invoices/invoice-customer-fields';
import { ReceiptField, receiptError } from '@/components/invoices/receipt-field';
import {
    DraftNumberInput,
    LINE_HINT_CLASS,
    LineChip,
    LineField,
    LineHint,
    LineReadout,
    LineSection,
    PosCartTable,
    type PosPriceError,
} from '@/components/pos/cart-table';
import { joinMeta, priceTierMeta } from '@/components/pos/price-tier-meta';
import {
    ShipmentFields,
    newShipment,
    savedShipment,
    shipmentFee,
    shipmentPayload,
    withCustomerAddress,
    type ShipmentDraft,
} from '@/components/pos/shipment-fields';
import { PosStickyTotalBar } from '@/components/pos/sticky-total-bar';
import { AsyncCombobox, type AsyncOption } from '@/components/ui/async-combobox';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Combobox } from '@/components/ui/combobox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Separator } from '@/components/ui/separator';
import { Toaster } from '@/components/ui/sonner';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import AppLayout from '@/layouts/app-layout';
import { invoiceTotals, tierFor } from '@/lib/invoice';
import { isMeasured, meterLabel, pricingTypeLabel, unitSuffix } from '@/lib/service-pricing';
import { cn, formatCurrency, formatDateTimeNumeric, formatQty, searchPosItems, todayIso } from '@/lib/utils';
import serviceInvoice from '@/routes/invoices/service';
import service from '@/routes/pos/service';
import quotations from '@/routes/quotations';
import { type BreadcrumbItem, type SharedData } from '@/types';
import {
    type EditServiceInvoice,
    type InvoiceHelper,
    type LineAgentCommissionType,
    type LineAgentEntry,
    type PosAgent,
    type PosCustomer,
    type PosLoyalty,
    type PosPaymentMethod,
    type PosQuotation,
    type PosService,
    type PosShippingProvider,
    type PosShippingZone,
    type ServiceCartLine,
} from '@/types/pos';
import { Head, router, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowRight,
    Award,
    BadgePercent,
    CalendarClock,
    Folder,
    Info,
    Lock,
    Package,
    Plus,
    Printer,
    Ruler,
    Save,
    Search,
    Star,
    StickyNote,
    Tag,
    X,
} from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';

/** Fetches branch customers from the async POS lookup, shaped for the picker. */
async function fetchCustomerOptions(query: string): Promise<AsyncOption<PosCustomer>[]> {
    const res = await fetch(`/pos/customers/search?q=${encodeURIComponent(query)}`, {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    });
    if (!res.ok) return [];
    const json = (await res.json()) as { data: PosCustomer[] };
    return json.data.map((c) => ({ value: String(c.id), label: `${c.fullName} — ${c.phone}`, data: c }));
}

const CUSTOMER_SENTINEL: AsyncOption<PosCustomer> = { value: 'none', label: '— عميل عابر —' };

interface Props {
    services: PosService[];
    agents: PosAgent[];
    paymentMethods: PosPaymentMethod[];
    vatPct: number;
    loyalty: PosLoyalty;
    /** Task 93 — delivery: the branch's providers and price zones. */
    shippingProviders: PosShippingProvider[];
    shippingZones: PosShippingZone[];
    /** Management types the value by hand; the employee chooses the zone, and its price rules. */
    canEditShippingFee: boolean;
    /** The branch's employees who can be added as helpers — except the invoice owner. */
    helperOptions: { id: number; name: string }[];
    /** Present only when an existing invoice is re-opened to edit it — or, without `id`, seeded from a quotation. */
    invoice?: EditServiceInvoice;
    /** A quotation: edited here without payment, or converted to a new invoice. */
    quotation?: PosQuotation;
}

type InvoiceStatus = 'paid' | 'due';

interface AppliedCoupon {
    code: string;
    type: 'percentage' | 'fixed';
    value: number;
}

const round2 = (n: number) => Math.round((n + Number.EPSILON) * 100) / 100;

/** Splits the stored "YYYY-MM-DD HH:MM" into the picker's two parts. */
function splitDeliveryAt(value: string | null | undefined): { date: string; time: string } {
    if (!value) return { date: '', time: '' };
    const [date = '', time = ''] = value.trim().split(' ');
    return { date, time: time.slice(0, 5) };
}

/**
 * The measuring units in a single piece: the square meter multiplies two dimensions, and the linear
 * meter measures one, saved in widthCm alone (Task 80). Zero for a per-unit service.
 */
const lineAreaSqm = (line: ServiceCartLine) =>
    line.pricingType === 'linear' ? (line.widthCm ?? 0) / 100 : ((line.widthCm ?? 0) / 100) * ((line.heightCm ?? 0) / 100);

/**
 * The billed units on the line: the piece count for a per-unit service, and the total measuring
 * units (quantity × the piece's measure) for a service priced by dimensions — since its price is a
 * measuring unit's price, not a piece's.
 */
const lineUnits = (line: ServiceCartLine) => (isMeasured(line.pricingType) ? line.qty * lineAreaSqm(line) : line.qty);

/** The line total — the server's own formula: units × price, with only the sum rounded. */
const lineTotal = (line: ServiceCartLine) => round2(lineUnits(line) * line.unitPrice * (1 - line.discountPct / 100));

/**
 * A single piece's price on a measured line = its measure × the measuring unit's price — display
 * only.
 */
const linePiecePrice = (line: ServiceCartLine) => round2(lineAreaSqm(line) * line.unitPrice);

/** Does the line have complete dimensions? Linear needs one dimension and square needs two. */
const lineHasSize = (line: ServiceCartLine) => !!line.widthCm && (line.pricingType === 'linear' || !!line.heightCm);

/**
 * Did the line exceed the service's price cap? The cap measures the typed price itself in both
 * cases — the unit price or the meter price — not the line total however large the dimensions.
 * Rounded as the server rounds: two decimals.
 */
const isLineOverPriceCap = (line: ServiceCartLine): boolean =>
    line.maxSellingPrice !== null && line.maxSellingPrice > 0 && round2(line.unitPrice) > round2(line.maxSellingPrice);

/**
 * The line's full materials cost — the per-unit amount multiplied by the **billed units**, as the
 * server does (Task 63): the piece count for a per-unit service, and the square meters for a
 * service by the meter. Zero when the switch is off, even if the service carries a default value.
 */
const lineMaterialsTotal = (line: ServiceCartLine) => (line.hasMaterials ? round2(round2(Math.max(0, line.materialsCost)) * lineUnits(line)) : 0);

/**
 * The materials cost of **a single unit** on the line, net as defined. Zero when the line has no
 * materials. This is the number deducted from the commission base, and it has not changed.
 */
const lineMaterialsUnitCost = (line: ServiceCartLine) => (line.hasMaterials ? round2(Math.max(0, line.materialsCost)) : 0);

/**
 * A line whose service prices its material at sale time (Task 77) and whose cost has not been typed
 * yet. Zero is accepted today — the block that used to refuse the invoice was lifted — but it is
 * seen before it goes through: without a cost the price floor taken from materials falls away and
 * commission is computed on the full net, so overlooking it costs the center, not the employee.
 */
const lineMaterialsCostMissing = (line: ServiceCartLine) => line.materialsCostIsOpen && line.hasMaterials && lineMaterialsUnitCost(line) <= 0;

/**
 * The material cost **including VAT** — the side the price is compared to in Task 65's floor,
 * because the typed price has included it since Task 37. A material at 20 = "type 23.00 or more".
 */
const lineMaterialsUnitCostGross = (line: ServiceCartLine, vatPct: number) => round2(lineMaterialsUnitCost(line) * (1 + vatPct / 100));

/**
 * The line's price floor (Task 65) — the higher of the two limits, both **including VAT**: the
 * lowest price defined on the service (Task 64, which is a price, so it is read as including VAT as
 * typed) and the unit's materials cost raised by VAT. Zero means no floor.
 */
const linePriceFloor = (line: ServiceCartLine, vatPct: number) => Math.max(line.minSellingPrice ?? 0, lineMaterialsUnitCostGross(line, vatPct));

/**
 * The price actually received per unit: after the line's discount and including VAT — the same
 * thing the server measures. It differs from the cap in the discount, not in VAT: the cap measures
 * what was typed before the discount to protect the customer, and the floor measures after the
 * discount to protect the center from a discount that brings the price below cost.
 */
const lineEffectiveUnitPrice = (line: ServiceCartLine) => round2(line.unitPrice * (1 - line.discountPct / 100));

/** Did the line drop below its floor? */
const isLineUnderPriceFloor = (line: ServiceCartLine, vatPct: number): boolean => {
    const floor = linePriceFloor(line, vatPct);

    return floor > 0 && lineEffectiveUnitPrice(line) < round2(floor);
};

/**
 * The line's commission-owner share — mirrors the server formulas. Only the percentage case divides
 * VAT out of its base; a fixed or per-sqm rate is an agreed SAR figure with no tax inside it to
 * strip.
 *
 * Task 69: and only the percentage case bears the line's materials cost, when this branch's terms
 * with the owner say so. The owner has to be passed in because that flag lives on the agent, not on
 * the cart line — and the preview must land on the server's figure or the cashier reads 8.70 while
 * 7.70 saves.
 */
/**
 * The balance of a product sold as a service (client answers — note 4): the product is its own
 * service's material, so its balance is the snapshot of the service's materials from when the
 * screen was opened. Advisory — the deduction is at the first payment.
 */
function ProductStock({ service }: { service: PosService }) {
    const material = service.productId ? service.materials?.find((m) => m.productId === service.productId) : undefined;
    if (material === undefined) return null;
    const stock = material.availableStock;

    // Task 282: the other branches' quantities on hover (the browser's title, like Task 279's
    // tiers).
    const others = service.otherBranchesStock;
    const title = others.length
        ? [
              ...others.map((o) => `${o.branchName}: ${formatQty(o.stock)}`),
              `الإجمالي: ${formatQty(others.reduce((sum, o) => sum + o.stock, stock))}`,
          ].join('\n')
        : undefined;

    return (
        <span title={title} className={cn('text-xs', stock > 0 ? 'text-emerald-600' : 'text-destructive')}>
            متوفر: {formatQty(stock)}
            {material.reservedStock > 0 && <span className="text-amber-600"> · محجوز {formatQty(material.reservedStock)}</span>}
        </span>
    );
}

/**
 * The employee's commission as shown on the card and the line: a percentage or a fixed amount per
 * unit.
 */
function commissionLabel(s: Pick<PosService, 'commissionFixed' | 'baseCommissionPct'>): string {
    return s.commissionFixed != null ? `${formatCurrency(s.commissionFixed)} للوحدة` : `${s.baseCommissionPct}%`;
}

/**
 * A single commission owner's commission on the line — on the line's own base, independent of the
 * others (Task 251).
 */
function lineAgentCommission(line: ServiceCartLine, entry: LineAgentEntry, vatPct: number, agents: PosAgent[]): number {
    switch (entry.type) {
        case 'percentage': {
            const netBeforeVat = round2(lineTotal(line) / (1 + vatPct / 100));
            const deducts = agents.find((a) => a.id === entry.agentId)?.deductMaterials ?? false;
            // Materials dearer than the line leave no commission, never a
            // negative one — the same clamp the employee's base uses.
            const base = deducts ? Math.max(0, round2(netBeforeVat - lineMaterialsTotal(line))) : netBeforeVat;

            return round2((base * entry.value) / 100);
        }
        case 'fixed':
            return round2(entry.value * line.qty);
        case 'per_sqm':
            return round2(lineUnits(line) * entry.value);
    }
}

/** The sum of the commission owners' commissions on the line. */
function lineAgentsTotal(line: ServiceCartLine, vatPct: number, agents: PosAgent[]): number {
    return round2(line.agents.reduce((sum, entry) => sum + lineAgentCommission(line, entry, vatPct, agents), 0));
}

/**
 * The star button alone (Task 76). It lives on top of the service button, not inside it — a button
 * within a button is an invalid structure — and stops the click from propagating so it does not add
 * the service to the cart. The cancelled `onMouseDown` keeps the focus in the search field, so the
 * results list does not close under the finger.
 */
function FavoriteStar({ isFavorite, onToggle, className }: { isFavorite: boolean; onToggle: () => void; className?: string }) {
    return (
        <button
            type="button"
            title={isFavorite ? 'إزالة من المفضّلة' : 'إضافة إلى المفضّلة'}
            aria-label={isFavorite ? 'إزالة من المفضّلة' : 'إضافة إلى المفضّلة'}
            aria-pressed={isFavorite}
            onMouseDown={(e) => e.preventDefault()}
            onClick={(e) => {
                e.stopPropagation();
                onToggle();
            }}
            className={cn('text-muted-foreground absolute rounded-md p-1.5 transition hover:text-amber-500', className)}
        >
            <Star className={cn('size-3.5', isFavorite && 'fill-amber-400 text-amber-400')} />
        </button>
    );
}

/**
 * A service card in the available services grid, with the star button (Task 76).
 */
function ServiceTile({
    service: s,
    isFavorite,
    onPick,
    onToggleFavorite,
}: {
    service: PosService;
    isFavorite: boolean;
    onPick: () => void;
    onToggleFavorite: () => void;
}) {
    return (
        <div className="relative">
            <button
                type="button"
                onClick={onPick}
                className="hover:bg-accent flex w-full flex-col items-start gap-1 rounded-lg border p-3 pe-9 text-right text-sm transition"
            >
                {/* Task 291: the product's picture; the click still adds it, and enlarging is on the line. */}
                {s.imageUrl && <img src={s.imageUrl} alt="" loading="lazy" className="h-20 w-full rounded-md object-contain" />}
                <span className="line-clamp-2 font-medium">{s.name}</span>
                <span className="flex w-full items-center justify-between gap-1">
                    <span className="text-muted-foreground text-xs">عمولة {commissionLabel(s)}</span>
                    <ProductStock service={s} />
                </span>
            </button>
            <FavoriteStar isFavorite={isFavorite} onToggle={onToggleFavorite} className="end-1.5 top-1.5" />
        </div>
    );
}

export default function ServicePos({
    services,
    agents,
    paymentMethods,
    vatPct,
    loyalty,
    shippingProviders,
    shippingZones,
    canEditShippingFee,
    helperOptions,
    invoice,
    quotation,
}: Props) {
    const { props } = usePage<SharedData>();
    // Employees may only raise DUE (pending) invoices for an accountant to review; the paid/due
    // toggle is hidden for them and the status is locked to 'due'.
    const isEmployee = props.auth.role === 'employee';
    // Task 248: the two managers swap the service of any line; others choose it for the manual line
    // alone.
    const canChangeService = props.auth.role === 'super-admin' || props.auth.role === 'branch-admin';
    const [changingServiceKey, setChangingServiceKey] = useState<string | null>(null);
    // Task 54: the materials cost is deducted from the employee's commission, so they read it and
    // do not type it — and for them alone the "has materials" switch is hidden: turning it off
    // raises their commission just as zeroing the amount does.
    const canToggleMaterials = !isEmployee;
    // Task 77: the only exception is a decision per line, not per user — a service defined as "has
    // materials" with a zero cost means "set at sale time", so the employee types it here. The real
    // constraint is on the server (CalculateServiceInvoiceAction), as before.
    const canEditMaterialsCost = (line: ServiceCartLine) => !isEmployee || line.materialsCostIsOpen;
    /**
     * The two selling price limits bind the employee alone — the accountant and branch manager sell
     * at what they see fit, exactly as the server decides. The message shows under the price field
     * and blocks saving with it.
     *
     * Task 81: the visible text is a single line naming the limit and its number ("lowest selling
     * price 51.75"), and the detail moves to `detail`, shown on hover. It is not dropped: the
     * materials floor (Task 65) is a number that **shows on no screen** — it comes from the net
     * cost multiplied by VAT — so whoever removes the bridge leaves the employee looking for a
     * number they do not know the origin of.
     */
    const priceBoundError = (line: ServiceCartLine): PosPriceError | null => {
        if (!isEmployee) return null;

        const unit = isMeasured(line.pricingType) ? ' للمتر' : '';

        if (isLineOverPriceCap(line)) {
            const cap = formatCurrency(line.maxSellingPrice ?? 0);

            return {
                text: `أعلى سعر للبيع ${cap}${unit}`,
                // The cap measures what was typed before the discount (it protects the customer) —
                // a deliberate distinction from the floor since Task 65, so their wording is not
                // unified.
                detail: `أعلى سعر للبيع ${cap}${unit} ويُقاس على السعر المكتوب قبل الخصم، والمكتوب ${formatCurrency(line.unitPrice)}${unit}.`,
            };
        }

        if (isLineUnderPriceFloor(line, vatPct)) {
            const floor = linePriceFloor(line, vatPct);
            const gross = lineMaterialsUnitCostGross(line, vatPct);
            const written = formatCurrency(lineEffectiveUnitPrice(line));
            // The materials part mentions its net origin too, otherwise the employee would look for
            // the 23.00 on a screen where 20.00 was typed.
            const source =
                gross > (line.minSellingPrice ?? 0)
                    ? `مصدر الأرضية تكلفة الخامات ${formatCurrency(lineMaterialsUnitCost(line))}${unit} + ضريبة ${vatPct}%`
                    : `أقل سعر للبيع معرَّف على الخدمة ${formatCurrency(floor)}${unit}`;

            return {
                text: `أقل سعر للبيع ${formatCurrency(floor)}${unit}`,
                // The floor measures what is received after the discount (it protects the center).
                detail: `${source} = ${formatCurrency(floor)}${unit} شاملة الضريبة، وتُقاس على المقبوض بعد الخصم — والمكتوب ${written}${unit}.`,
            };
        }

        return null;
    };
    const isEditing = !!invoice?.id;
    // Editing a quotation: the same form without a status, payment or points.
    const quoting = quotation?.mode === 'edit';
    const converting = quotation?.mode === 'convert';
    const lineSeq = useRef(0);
    const [search, setSearch] = useState('');
    const [searchFocused, setSearchFocused] = useState(false);
    // Seed the cart from the invoice being edited, minting a stable key per line.
    const [cart, setCart] = useState<ServiceCartLine[]>(() =>
        (invoice?.lines ?? []).map((l) => {
            lineSeq.current += 1;
            return applyTier({
                key: `e-${l.branchServiceId}-${lineSeq.current}`,
                branchServiceId: l.branchServiceId,
                name: l.name,
                notes: l.notes ?? '',
                noteExamples: l.noteExamples ?? [],
                unitPrice: l.unitPrice,
                qty: l.qty,
                discountPct: l.discountPct,
                maxDiscountPct: l.maxDiscountPct,
                maxSellingPrice: l.maxSellingPrice ?? null,
                minSellingPrice: l.minSellingPrice ?? null,
                baseCommissionPct: l.baseCommissionPct,
                commissionFixed: l.commissionFixed ?? null,
                hasMaterials: l.hasMaterials ?? false,
                materialsCost: l.materialsCost ?? 0,
                deductMaterials: l.deductMaterials ?? true,
                materialsCostIsOpen: l.materialsCostIsOpen ?? false,
                // Stock materials are read from the service, not the line's snapshot: they were not
                // saved on it, and the balance warning is about today, not the invoicing day.
                materials: services.find((s) => s.id === l.branchServiceId)?.materials ?? [],
                isManual: false,
                pricingType: l.pricingType ?? 'unit',
                pricePerSqm: l.pricePerSqm ?? 0,
                // The saved price stays — opening an invoice does not reprice it (Task 241).
                priceTiers: l.priceTiers ?? [],
                tierPriced: false,
                agentCommissionPerSqm: l.agentCommissionPerSqm ?? 0,
                widthCm: l.widthCm,
                heightCm: l.heightCm,
                agents: l.agents ?? [],
            });
        }),
    );
    // The chosen customer is held in full (fetched on demand) rather than looked up
    // from a preloaded list, so 10k+ customers never ship to the browser.
    const [selectedCustomer, setSelectedCustomer] = useState<PosCustomer | null>(invoice?.customer ?? null);
    // Customer details, editable while re-editing a DUE invoice. Saved on the same
    // endpoint the accountant's review queue uses; the server decides what this
    // employee may rewrite on a record shared by all of that customer's invoices.
    const [customerEdit, setCustomerEdit] = useState<InvoiceCustomerFormData>({
        full_name: invoice?.customer?.fullName ?? '',
        phone: invoice?.customer?.phone ?? '',
        tax_number: invoice?.customer?.taxNumber ?? '',
    });
    const [customerErrors, setCustomerErrors] = useState<InvoiceCustomerErrors>({});
    const [savingCustomer, setSavingCustomer] = useState(false);
    const customerId = selectedCustomer ? String(selectedCustomer.id) : 'none';
    // A service invoice may carry several agents (shared rebate). There is no
    // longer a picker on this screen — agents come from the customer's own link
    // (or from the invoice being edited) and still drive discount/rebate.
    const [agentIds, setAgentIds] = useState<number[]>(invoice?.agentIds ?? []);
    const [walkinName, setWalkinName] = useState('');
    const [walkinPhone, setWalkinPhone] = useState('');
    const [walkinTaxNumber, setWalkinTaxNumber] = useState('');
    const [status, setStatus] = useState<InvoiceStatus>(isEmployee ? 'due' : 'paid');
    const [paymentMethodId, setPaymentMethodId] = useState<number | null>(invoice?.paymentMethodId ?? null);
    const [receipts, setReceipts] = useState<File[]>([]);
    const [couponCode, setCouponCode] = useState(invoice?.coupon?.code ?? '');
    const [appliedCoupon, setAppliedCoupon] = useState<AppliedCoupon | null>(
        invoice?.coupon ? { code: invoice.coupon.code, type: invoice.coupon.type, value: invoice.coupon.value } : null,
    );
    const [couponLoading, setCouponLoading] = useState(false);
    const [redeemPoints, setRedeemPoints] = useState(invoice?.pointsRedeemed ? String(invoice.pointsRedeemed) : '');
    // Remark about the whole order, printed under the lines table — distinct
    // from the per-line detail edited inside each cart row.
    const [notes, setNotes] = useState(invoice?.notes ?? '');
    // Task 95: an internal note for employees and management — it neither reaches the customer nor
    // is printed.
    const [internalNotes, setInternalNotes] = useState(invoice?.internalNotes ?? '');
    // The work's delivery date — captured as a separate date and time and sent as "YYYY-MM-DD
    // HH:MM".
    const [deliveryDate, setDeliveryDate] = useState(() => splitDeliveryAt(invoice?.deliveryAt).date);
    const [deliveryTime, setDeliveryTime] = useState(() => splitDeliveryAt(invoice?.deliveryAt).time);
    const [submitting, setSubmitting] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    // ── Task 93: delivery ────────────────────────────────────────────
    // "Delivery" here is shipping the order to the customer, not the work's delivery date above —
    // two entirely different fields, hence everything about it is named shipping in the code. Task
    // 170: several deliveries, each with its driver, address and value; and the invoice's fee is
    // their sum.
    const [shipments, setShipments] = useState<ShipmentDraft[]>(() => (invoice?.shipments ?? []).map(savedShipment));
    const shippingAmount = round2(shipments.reduce((sum, s) => sum + shipmentFee(s, shippingZones, canEditShippingFee), 0));
    const updateShipment = (key: string, next: ShipmentDraft) => setShipments((list) => list.map((s) => (s.key === key ? next : s)));

    // The helpers: each one's share is carved out of the invoice owner's commission base.
    const [helpers, setHelpers] = useState<InvoiceHelper[]>(() => invoice?.helpers ?? []);
    const updateHelper = (index: number, patch: Partial<InvoiceHelper>) =>
        setHelpers((list) => list.map((h, i) => (i === index ? { ...h, ...patch } : h)));

    useEffect(() => {
        if (props.success) {
            toast.success(props.success as string);
        }
    }, [props.success]);

    // Auto-fill the agent from the chosen customer's link and clear any pending
    // redemption when the customer changes — but not on the initial mount of an
    // edit, where both are already seeded from the invoice.
    const skipCustomerEffect = useRef(!!invoice);
    useEffect(() => {
        if (skipCustomerEffect.current) {
            skipCustomerEffect.current = false;
            return;
        }
        setRedeemPoints('');
        setAgentIds(selectedCustomer?.agentId ? [selectedCustomer.agentId] : []);
    }, [selectedCustomer]);

    const fetchCustomers = useCallback(fetchCustomerOptions, []);

    // Task 76: this employee's favorites. Saved on the server and updated locally at the same
    // moment, so the grid does not jump under the seller's finger in the middle of an invoice.
    const [favoriteIds, setFavoriteIds] = useState<number[]>(() => services.filter((s) => s.isFavorite).map((s) => s.id));

    const toggleFavorite = useCallback((id: number) => {
        setFavoriteIds((current) => (current.includes(id) ? current.filter((f) => f !== id) : [...current, id]));
        router.post(service.favorites.toggle.url(id), {}, { preserveScroll: true, preserveState: true });
    }, []);

    // Favorites first, then the server's order (sort_order then name — Task 82).
    const favoriteServices = useMemo(() => services.filter((s) => favoriteIds.includes(s.id)), [services, favoriteIds]);
    const otherServices = useMemo(() => services.filter((s) => !favoriteIds.includes(s.id) && !s.productId), [services, favoriteIds]);
    // Products sold as services are in their own section; favorited ones stay in favorites alone.
    const productServices = useMemo(() => services.filter((s) => !favoriteIds.includes(s.id) && !!s.productId), [services, favoriteIds]);
    // A category with two products or more shows as a card that opens its products; a product alone
    // in its category (or without one) shows directly. Counted by hand rather than with
    // Object.groupBy: iPads older than iOS 17.4 do not know it.
    const productCategoryCounts = useMemo(() => {
        const counts = new Map<string, number>();
        productServices.forEach((s) => s.productCategory && counts.set(s.productCategory, (counts.get(s.productCategory) ?? 0) + 1));
        return counts;
    }, [productServices]);
    const [openCategory, setOpenCategory] = useState<string | null>(null);
    const renderTiles = (list: typeof services, leading?: React.ReactNode) => (
        <div className="grid max-h-64 grid-cols-2 gap-2 overflow-y-auto sm:grid-cols-3">
            {leading}
            {list.map((s) => (
                <ServiceTile key={s.id} service={s} isFavorite={false} onPick={() => addService(s)} onToggleFavorite={() => toggleFavorite(s.id)} />
            ))}
        </div>
    );

    // Favorites come first within the search results too, not in the grid alone.
    const filteredServices = useMemo(
        () => searchPosItems(services, search, (s) => Number(favoriteIds.includes(s.id))),
        [services, search, favoriteIds],
    );

    const subtotal = useMemo(() => round2(cart.reduce((sum, l) => sum + lineTotal(l), 0)), [cart]);
    // The total materials cost — internal, and does not touch what the customer pays. The stock
    // material shortage across the whole cart, summed by product rather than by line: a material
    // consumed by two services on the same invoice only shows its shortage after summing them.
    // Purely advisory — the balance is a snapshot from when the screen was opened, and the binding
    // check is at approval on the server.
    const materialsShortfall = useMemo(() => {
        const demand = new Map<number, { name: string; unitName: string | null; required: number; available: number; reserved: number }>();

        for (const line of cart) {
            const units = lineUnits(line);
            if (units <= 0) continue;

            for (const material of line.materials ?? []) {
                const row = demand.get(material.productId) ?? {
                    name: material.name,
                    unitName: material.unitName,
                    required: 0,
                    // Task 276: what is reserved for unsettled invoices is outside what is
                    // available — a warning, not a block.
                    available: round2(material.availableStock - material.reservedStock),
                    reserved: material.reservedStock,
                };
                row.required = round2(row.required + round2(material.qtyPerUnit * units * (1 + material.wastePct / 100)));
                demand.set(material.productId, row);
            }
        }

        return [...demand.values()].filter((row) => row.required > row.available);
    }, [cart]);

    const materialsTotal = useMemo(() => round2(cart.reduce((sum, l) => sum + lineMaterialsTotal(l), 0)), [cart]);

    /**
     * The cart error shown above the table. The server returns line errors under keys like
     * `lines.0.materials_cost`, and the screen used to read only `lines` itself, so the rest were
     * swallowed and the save was refused without a stated reason — they are all gathered here
     * without repetition.
     */
    const cartError = useMemo(() => {
        const messages = Object.entries(errors)
            .filter(([key]) => key === 'lines' || key.startsWith('lines.'))
            .map(([, message]) => message);

        return messages.length > 0 ? [...new Set(messages)].join(' — ') : undefined;
    }, [errors]);
    const selectedAgents = useMemo(() => agents.filter((a) => agentIds.includes(a.id)), [agentIds, agents]);
    const selectedPaymentMethod = useMemo(() => paymentMethods.find((m) => m.id === paymentMethodId) ?? null, [paymentMethods, paymentMethodId]);
    const requiresReceipt = selectedPaymentMethod?.requiresAttachment ?? false;

    // What is sent to the server: a date alone is not enough of an appointment, so midday is
    // assumed with it.
    const deliveryAt = useMemo(() => (deliveryDate ? `${deliveryDate} ${deliveryTime || '12:00'}` : null), [deliveryDate, deliveryTime]);

    // Loyalty benefits apply only to an eligible customer with no agent on the
    // invoice. Pipeline mirrors the server: subtotal → tier → coupon → agent → points.
    const loyaltyOn = loyalty.active && !!selectedCustomer?.loyaltyEligible && agentIds.length === 0;

    const tierDiscount = useMemo(
        () => (loyaltyOn && selectedCustomer ? round2((subtotal * selectedCustomer.tierDiscountPct) / 100) : 0),
        [loyaltyOn, selectedCustomer, subtotal],
    );
    const afterTier = useMemo(() => round2(subtotal - tierDiscount), [subtotal, tierDiscount]);
    const couponDiscount = useMemo(() => {
        if (!appliedCoupon) return 0;
        const raw = appliedCoupon.type === 'percentage' ? (afterTier * appliedCoupon.value) / 100 : appliedCoupon.value;
        return round2(Math.min(raw, afterTier));
    }, [appliedCoupon, afterTier]);
    const afterCoupon = useMemo(() => round2(afterTier - couponDiscount), [afterTier, couponDiscount]);
    // Discount-mode agents stack: each rate applied to the post-coupon base, then
    // summed and capped at that base (mirrors the server).
    const agentDiscount = useMemo(
        () =>
            round2(
                Math.min(
                    selectedAgents
                        .filter((a) => a.discountMode === 'discount')
                        .reduce((sum, a) => sum + (a.discountType === 'fixed' ? a.rate : (afterCoupon * a.rate) / 100), 0),
                    afterCoupon,
                ),
            ),
        [selectedAgents, afterCoupon],
    );
    const afterAgent = useMemo(() => round2(afterCoupon - agentDiscount), [afterCoupon, agentDiscount]);
    const pointsDiscount = useMemo(() => {
        if (!loyaltyOn || !loyalty.redemptionRate) return 0;
        const pts = Number(redeemPoints) || 0;
        if (pts <= 0) return 0;
        return round2(Math.min(pts / loyalty.redemptionRate, afterAgent));
    }, [loyaltyOn, redeemPoints, loyalty.redemptionRate, afterAgent]);
    // The prices entered include VAT: what remains after the discounts is the total the customer
    // pays, and VAT is extracted from within it by subtraction. It matches the server literally.
    //
    // Task 93: two pots, as on the server — the services' money alone is the base of every
    // commission, and the delivery fee is added after the whole chain of discounts, so neither a
    // coupon nor a tier discounts it, and it enters no commission base. The extra discount recorded
    // at collection stays when the invoice is edited — like the server.
    const manualDiscount = useMemo(
        () => round2(Math.min(invoice?.manualDiscount ?? 0, afterAgent - pointsDiscount)),
        [invoice?.manualDiscount, afterAgent, pointsDiscount],
    );
    const servicesTotal = useMemo(() => round2(afterAgent - pointsDiscount - manualDiscount), [afterAgent, pointsDiscount, manualDiscount]);
    const servicesNet = useMemo(() => round2(servicesTotal / (1 + vatPct / 100)), [servicesTotal, vatPct]);
    const total = useMemo(() => round2(servicesTotal + shippingAmount), [servicesTotal, shippingAmount]);
    const netBeforeVat = useMemo(() => round2(total / (1 + vatPct / 100)), [total, vatPct]);
    const vatAmount = useMemo(() => round2(total - netBeforeVat), [total, netBeforeVat]);
    // Employee commission is earned on that net value, after every invoice-level discount (tier,
    // coupon, agent discount, points) and after the line's own materials cost. Mirrors the server
    // line by line: each line takes its share of netBeforeVat proportionally to its gross subtotal,
    // subtracts its materials (never scaled — a real SAR cost, clamped so commission can't go
    // negative), then applies the rate. Stays an estimate — it uses the service base rate, not the
    // employee's own rate. The helpers' shares are net of VAT, as on the server: an amount is
    // divided by (1 + VAT), and a percentage is of the net services money.
    const helpersShare = useMemo(
        () =>
            round2(
                helpers.reduce(
                    (sum, h) =>
                        sum + (h.shareType === 'percentage' ? round2((servicesNet * h.shareValue) / 100) : round2(h.shareValue / (1 + vatPct / 100))),
                    0,
                ),
            ),
        [helpers, servicesNet, vatPct],
    );
    const commission = useMemo(() => {
        if (subtotal <= 0) return 0;
        const ratio = servicesNet / subtotal;
        const bases = cart.map((l) => {
            const lineNet = round2(lineTotal(l) * ratio);
            return l.deductMaterials ? round2(lineNet - Math.min(lineMaterialsTotal(l), lineNet)) : lineNet;
        });
        const pool = round2(bases.reduce((sum, b) => sum + b, 0));
        // What the helpers' shares take comes out of the invoice owner's base.
        const kept = pool > 0 ? Math.max(0, pool - helpersShare) / pool : 1;

        // A fixed commission: the amount × the quantity without materials — as in
        // CalculateServiceInvoiceAction::commissions().
        return round2(
            cart.reduce(
                (sum, l, i) =>
                    sum +
                    (l.commissionFixed != null
                        ? round2(l.commissionFixed * l.qty * kept)
                        : round2((round2(bases[i] * kept) * l.baseCommissionPct) / 100)),
                0,
            ),
        );
    }, [cart, servicesNet, subtotal, helpersShare]);
    // The breakdown shown to the cashier: a subtotal and discounts net of VAT, which the column
    // adds up with VAT to equal the total to the cent — the same derivation as the invoice screen
    // and the print.
    const totals = useMemo(
        () =>
            invoiceTotals({
                vatPct,
                vatAmount,
                totalAmount: total,
                shippingFee: shippingAmount,
                discounts: [tierDiscount, couponDiscount, agentDiscount, pointsDiscount, manualDiscount],
            }),
        [vatPct, vatAmount, total, shippingAmount, tierDiscount, couponDiscount, agentDiscount, pointsDiscount, manualDiscount],
    );
    // Each rebate-mode agent earns independently on the net-of-VAT value; the
    // preview shows their combined rebate.
    const agentRebate = useMemo(
        () =>
            round2(
                selectedAgents
                    .filter((a) => a.discountMode === 'rebate')
                    .reduce((sum, a) => sum + Math.min(a.discountType === 'fixed' ? a.rate : (servicesNet * a.rate) / 100, servicesNet), 0),
            ),
        [selectedAgents, servicesNet],
    );
    // Per-line commission owners' shares — informational: paid to the agents
    // later, never deducted from the customer's total.
    const lineAgentsCommission = useMemo(() => round2(cart.reduce((sum, l) => sum + lineAgentsTotal(l, vatPct, agents), 0)), [cart, vatPct, agents]);

    function addService(s: PosService) {
        setCart((prev) => {
            const existing = prev.find((l) => l.branchServiceId === s.id);
            if (existing) {
                return prev.map((l) => (l.key === existing.key ? applyTier({ ...l, qty: l.qty + 1 }) : l));
            }
            lineSeq.current += 1;
            return [
                ...prev,
                applyTier({
                    key: `s-${s.id}-${lineSeq.current}`,
                    branchServiceId: s.id,
                    name: s.name,
                    notes: '',
                    noteExamples: s.noteExamples ?? [],
                    // A meter line starts at the service's meter price, and a product at its
                    // selling price — editable; anything else at zero.
                    unitPrice: isMeasured(s.pricingType) || s.productId ? s.pricePerSqm : 0,
                    qty: 1,
                    discountPct: 0,
                    maxDiscountPct: s.maxDiscountPct,
                    maxSellingPrice: s.maxSellingPrice ?? null,
                    minSellingPrice: s.minSellingPrice ?? null,
                    baseCommissionPct: s.baseCommissionPct,
                    commissionFixed: s.commissionFixed ?? null,
                    hasMaterials: s.hasMaterials,
                    materialsCost: s.materialsCost,
                    deductMaterials: s.deductMaterials,
                    materialsCostIsOpen: s.materialsCostIsOpen,
                    materials: s.materials ?? [],
                    isManual: false,
                    pricingType: s.pricingType,
                    pricePerSqm: s.pricePerSqm,
                    priceTiers: s.priceTiers ?? [],
                    tierPriced: true,
                    agentCommissionPerSqm: s.agentCommissionPerSqm,
                    widthCm: null,
                    heightCm: null,
                    agents: [],
                }),
            ];
        });
        setSearch('');
    }

    /** Pick a customer and re-seed the editable details from that record. */
    function pickCustomer(customer: PosCustomer | null) {
        // A customer from another branch was found by their mobile: filled in as a walk-in, and
        // saving the invoice links them to this branch.
        if (customer && !customer.linked) {
            setWalkinName(customer.fullName);
            setWalkinPhone(customer.phone);
            setWalkinTaxNumber(customer.taxNumber ?? '');
            customer = null;
        }

        setSelectedCustomer(customer);
        setCustomerEdit({
            full_name: customer?.fullName ?? '',
            phone: customer?.phone ?? '',
            tax_number: customer?.taxNumber ?? '',
        });
        setCustomerErrors({});

        // Task 93: their default address is selected, followed by its zone and price — so the
        // cashier neither guesses a distance nor searches for a district. Switching the customer
        // clears the previous one's address from every delivery, otherwise an order would be
        // shipped to another customer's address.
        const preferred = customer?.addresses?.find((address) => address.isDefault) ?? null;
        setShipments((list) => list.map((s) => withCustomerAddress(s, preferred)));
    }

    // Nothing to submit until one of the three fields differs from the record.
    const customerDetailsChanged =
        selectedCustomer !== null &&
        (customerEdit.full_name.trim() !== selectedCustomer.fullName ||
            customerEdit.phone.trim() !== selectedCustomer.phone ||
            customerEdit.tax_number.trim() !== (selectedCustomer.taxNumber ?? ''));

    function saveCustomer() {
        if (!invoice?.id || !selectedCustomer) return;
        const payload = {
            full_name: customerEdit.full_name.trim(),
            phone: customerEdit.phone.trim(),
            tax_number: customerEdit.tax_number.trim(),
        };
        setSavingCustomer(true);
        setCustomerErrors({});
        router.patch(serviceInvoice.updateCustomer(invoice.id).url, payload, {
            preserveScroll: true,
            preserveState: true,
            onError: (e) => setCustomerErrors({ full_name: e.full_name, phone: e.phone, tax_number: e.tax_number }),
            onSuccess: () => {
                setSelectedCustomer((c) =>
                    c ? { ...c, fullName: payload.full_name, phone: payload.phone, taxNumber: payload.tax_number || null } : c,
                );
                toast.success('تم حفظ بيانات العميل.');
            },
            onFinish: () => setSavingCustomer(false),
        });
    }

    function addManualLine() {
        lineSeq.current += 1;
        setCart((prev) => [
            ...prev,
            {
                key: `m-${lineSeq.current}`,
                branchServiceId: null,
                name: '',
                notes: '',
                noteExamples: [],
                unitPrice: 0,
                qty: 1,
                discountPct: 0,
                maxDiscountPct: 0,
                maxSellingPrice: null,
                minSellingPrice: null,
                baseCommissionPct: 0,
                hasMaterials: false,
                materialsCost: 0,
                deductMaterials: true,
                materialsCostIsOpen: false,
                materials: [],
                isManual: true,
                pricingType: 'unit',
                pricePerSqm: 0,
                priceTiers: [],
                tierPriced: false,
                agentCommissionPerSqm: 0,
                widthCm: null,
                heightCm: null,
                agents: [],
            },
        ]);
    }

    /**
     * Task 241: the line units' tier fills its price — unless the cashier typed one — and puts its
     * two limits in place of the service's (an empty one inherits the service's limit). The
     * counterpart of what the server does with the same numbers.
     */
    function applyTier(line: ServiceCartLine): ServiceCartLine {
        const tier = tierFor(line.priceTiers, lineUnits(line));
        if (!tier) return line;
        const service = services.find((s) => s.id === line.branchServiceId);
        return {
            ...line,
            unitPrice: line.tierPriced ? tier.price : line.unitPrice,
            maxSellingPrice: tier.max_price ?? service?.maxSellingPrice ?? null,
            minSellingPrice: tier.min_price ?? service?.minSellingPrice ?? null,
        };
    }

    function updateLine(key: string, patch: Partial<ServiceCartLine>) {
        // A price the cashier types stops the tier from filling it; and a change of quantity or
        // dimensions recomputes it.
        const tierPriced = (l: ServiceCartLine) => patch.tierPriced ?? ('unitPrice' in patch ? false : l.tierPriced);
        setCart((prev) => prev.map((l) => (l.key === key ? applyTier({ ...l, ...patch, tierPriced: tierPriced(l) }) : l)));
    }

    function selectLineService(line: ServiceCartLine, branchServiceId: number) {
        const s = services.find((x) => x.id === branchServiceId);
        if (!s) return;
        const cap = s.maxDiscountPct > 0 ? s.maxDiscountPct : 100;
        updateLine(line.key, {
            branchServiceId: s.id,
            name: s.name,
            noteExamples: s.noteExamples ?? [],
            maxDiscountPct: s.maxDiscountPct,
            maxSellingPrice: s.maxSellingPrice ?? null,
            minSellingPrice: s.minSellingPrice ?? null,
            baseCommissionPct: s.baseCommissionPct,
            commissionFixed: s.commissionFixed ?? null,
            // The materials are refilled from the new service — the service changed, so its
            // materials changed.
            hasMaterials: s.hasMaterials,
            materialsCost: s.materialsCost,
            deductMaterials: s.deductMaterials,
            materialsCostIsOpen: s.materialsCostIsOpen,
            materials: s.materials ?? [],
            discountPct: Math.min(cap, line.discountPct),
            pricingType: s.pricingType,
            pricePerSqm: s.pricePerSqm,
            priceTiers: s.priceTiers ?? [],
            tierPriced: true,
            agentCommissionPerSqm: s.agentCommissionPerSqm,
            // A meter line's price is the service's meter price; and the dimensions are emptied to
            // be entered again.
            ...(isMeasured(s.pricingType) || s.productId
                ? { unitPrice: s.pricePerSqm, widthCm: null, heightCm: null }
                : { widthCm: null, heightCm: null }),
            agents: line.agents.map((entry) => {
                // Task 153: the new service may carry a set commission for the same commission
                // owner.
                const term = s.agentTerms?.[entry.agentId];
                if (term) return { ...entry, type: term.type, value: term.value };
                // A per_sqm commission type no longer applies on a unit service.
                return !isMeasured(s.pricingType) && entry.type === 'per_sqm'
                    ? { ...entry, type: 'percentage' as LineAgentCommissionType, value: 0 }
                    : entry;
            }),
        });
    }

    /** Task 153: the agent's commission management set for this service, if any. */
    function agentTermFor(branchServiceId: number | null, agentId: number | null) {
        if (!branchServiceId || !agentId) return undefined;
        return services.find((s) => s.id === branchServiceId)?.agentTerms?.[agentId];
    }

    /**
     * Task 251: adds a commission owner to the line with their suggested terms; an agent does not
     * repeat within a line.
     */
    function addLineAgent(line: ServiceCartLine, agentId: number) {
        const agent = agents.find((a) => a.id === agentId);
        if (!agent || line.agents.some((e) => e.agentId === agentId)) return;
        // Task 153: management's commission for this agent on this service comes before any
        // suggestion. Sqm services default to the per-sqm rate from the service settings; otherwise
        // the agent's saved profile terms are the suggestion. All stay editable — the server
        // recomputes the amount from what is submitted.
        const term = agentTermFor(line.branchServiceId, agentId);
        const entry: LineAgentEntry = term
            ? { agentId, type: term.type, value: term.value }
            : isMeasured(line.pricingType) && line.agentCommissionPerSqm > 0
              ? { agentId, type: 'per_sqm', value: line.agentCommissionPerSqm }
              : { agentId, type: agent.discountType === 'fixed' ? 'fixed' : 'percentage', value: agent.rate };
        updateLine(line.key, { agents: [...line.agents, entry] });
    }

    function updateLineAgent(line: ServiceCartLine, agentId: number, patch: Partial<LineAgentEntry>) {
        updateLine(line.key, { agents: line.agents.map((e) => (e.agentId === agentId ? { ...e, ...patch } : e)) });
    }

    function changeQty(line: ServiceCartLine, delta: number) {
        const next = line.qty + delta;
        if (next < 1) return;
        updateLine(line.key, { qty: next });
    }

    function setDiscount(line: ServiceCartLine, value: number) {
        const cap = line.maxDiscountPct > 0 ? line.maxDiscountPct : 100;
        const clamped = Math.min(cap, Math.max(0, value || 0));
        if (value > cap) {
            toast.error(`الحد الأقصى للخصم على "${line.name}" هو ${cap}%`);
        }
        updateLine(line.key, { discountPct: clamped });
    }

    /**
     * The total typed and the price derived from it — the reverse of the usual direction. The
     * number the cashier types is what the customer will pay for the line: including VAT as
     * displayed, and **after** the discount, so the discount percentage is taken out of the divisor
     * to keep the discount as typed. A meter line has a meter price derived because its units are
     * its area, not its pieces. The price is rounded to two decimals like every price in the
     * system, so the total may come back lower than what was typed by a halala.
     */
    function setLineTotal(line: ServiceCartLine, total: number) {
        const divisor = lineUnits(line) * (1 - line.discountPct / 100);
        if (divisor <= 0) return;
        updateLine(line.key, { unitPrice: round2(total / divisor) });
    }

    /**
     * Task 286: the same item in another size — everything is copied but the dimensions, and the
     * details panel opens for them. Clicking the service's card still adds to the quantity.
     */
    function duplicateLine(line: ServiceCartLine) {
        lineSeq.current += 1;
        const copy = applyTier({
            ...line,
            key: `d-${line.branchServiceId}-${lineSeq.current}`,
            qty: 1,
            widthCm: null,
            heightCm: null,
            agents: line.agents.map((agent) => ({ ...agent })),
        });
        setCart((prev) => prev.flatMap((l) => (l.key === line.key ? [l, copy] : [l])));
    }

    function removeLine(key: string) {
        setCart((prev) => prev.filter((l) => l.key !== key));
    }

    async function applyCoupon() {
        const code = couponCode.trim();
        if (!code) return;
        setCouponLoading(true);
        try {
            const res = await fetch(`/coupons/validate?code=${encodeURIComponent(code)}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const data = await res.json();
            if (data.valid) {
                setAppliedCoupon({ code, type: data.type, value: Number(data.value) });
                toast.success('تم تطبيق الكوبون');
            } else {
                setAppliedCoupon(null);
                toast.error('الكوبون غير صالح أو منتهي الصلاحية');
            }
        } catch {
            toast.error('تعذر التحقق من الكوبون');
        } finally {
            setCouponLoading(false);
        }
    }

    function removeCoupon() {
        setAppliedCoupon(null);
        setCouponCode('');
    }

    function resetForm() {
        setCart([]);
        setSelectedCustomer(null);
        setAgentIds([]);
        setWalkinName('');
        setWalkinPhone('');
        setWalkinTaxNumber('');
        setPaymentMethodId(null);
        setReceipts([]);
        setStatus(isEmployee ? 'due' : 'paid');
        setRedeemPoints('');
        setNotes('');
        setInternalNotes('');
        setDeliveryDate('');
        setDeliveryTime('');
        // Task 93: the next invoice starts without a driver or address.
        setShipments([]);
        setHelpers([]);
        removeCoupon();
    }

    function submit(print: boolean) {
        if (cart.length === 0) {
            toast.error('أضف خدمة واحدة على الأقل');
            return;
        }
        if (cart.some((l) => l.isManual && !l.branchServiceId)) {
            toast.error('اختر خدمة لكل سطر يدوي');
            return;
        }
        if (cart.some((l) => isMeasured(l.pricingType) && !lineHasSize(l))) {
            toast.error('أدخل العرض والطول لخدمات المتر المربع');
            return;
        }
        const overCap = isEmployee ? cart.find(isLineOverPriceCap) : undefined;
        if (overCap) {
            toast.error(
                `سعر "${overCap.name}" يتجاوز أعلى سعر للبيع (${formatCurrency(overCap.maxSellingPrice ?? 0)}${
                    isMeasured(overCap.pricingType) ? ' للمتر' : ''
                })`,
            );
            return;
        }
        // The floor (Task 65) — the higher of the two limits: the materials cost and the lowest
        // defined price.
        const underFloor = isEmployee ? cart.find((l) => isLineUnderPriceFloor(l, vatPct)) : undefined;
        if (underFloor) {
            const reason = lineMaterialsUnitCostGross(underFloor, vatPct) > (underFloor.minSellingPrice ?? 0) ? 'تكلفة الخامات' : 'أقل سعر للبيع';
            toast.error(
                `سعر "${underFloor.name}" بعد الخصم يقلّ عن ${reason} (${formatCurrency(linePriceFloor(underFloor, vatPct))}${
                    isMeasured(underFloor.pricingType) ? ' للمتر' : ''
                } شاملة الضريبة)`,
            );
            return;
        }
        // The employee saves their pending invoice without a payment method; whoever approves it is
        // the one required to have it.
        if (!quoting && !isEmployee && !paymentMethodId) {
            toast.error('اختر طريقة الدفع قبل حفظ الفاتورة');
            return;
        }
        // A bank-transfer method needs a receipt — unless editing an invoice that
        // already carries one and keeps the same method.
        if (
            !quoting &&
            requiresReceipt &&
            receipts.length === 0 &&
            !(isEditing && invoice?.hasReceipt && paymentMethodId === invoice.paymentMethodId)
        ) {
            toast.error('يجب إرفاق إيصال التحويل لطريقة الدفع المحددة');
            return;
        }
        // A warning that does not block: a service whose material is priced at sale time went
        // through without a cost. The invoice is saved as is — the decision is the employee's — but
        // they are told its effect before it goes through.
        const missingMaterials = cart.filter(lineMaterialsCostMissing);
        if (missingMaterials.length > 0) {
            toast.warning(`بلا تكلفة خامات: ${missingMaterials.map((l) => l.name).join('، ')} — تُحفظ الفاتورة وتُحتسب العمولة على كامل الصافي.`);
        }

        setSubmitting(true);
        setErrors({});

        const payload: Record<string, unknown> = {
            customer_id: customerId === 'none' ? null : Number(customerId),
            agent_ids: agentIds,
            walkin_name: customerId === 'none' ? walkinName.trim() || null : null,
            walkin_phone: customerId === 'none' ? walkinPhone.trim() || null : null,
            walkin_tax_number: customerId === 'none' ? walkinTaxNumber.trim() || null : null,
            coupon_code: appliedCoupon?.code ?? null,
            redeem_points: loyaltyOn && Number(redeemPoints) > 0 ? Number(redeemPoints) : null,
            payment_method_id: paymentMethodId,
            receipts,
            notes: notes.trim() || null,
            internal_notes: internalNotes.trim() || null,
            delivery_at: deliveryAt,
            // Tasks 93, 170 — the deliveries.
            shipments: shipments.map((s) => shipmentPayload(s, canEditShippingFee)),
            helpers: helpers.map((h) => ({
                user_id: h.userId,
                branch_service_id: h.branchServiceId,
                share_type: h.shareType,
                share_value: h.shareValue,
            })),
            lines: cart.map((l) => ({
                branch_service_id: l.branchServiceId,
                notes: l.notes.trim() || null,
                qty: l.qty,
                unit_price: l.unitPrice,
                discount_pct: l.discountPct,
                width_cm: isMeasured(l.pricingType) ? l.widthCm : null,
                // Linear is a single dimension: the length is sent in width_cm and height_cm stays
                // empty.
                height_cm: l.pricingType === 'sqm' ? l.heightCm : null,
                has_materials: l.hasMaterials,
                materials_cost: l.hasMaterials ? l.materialsCost : 0,
                agents: l.agents.map((e) => ({ agent_id: e.agentId, commission_type: e.type, commission_value: e.value })),
            })),
        };

        // Editing PUTs (spoofed) back onto the same invoice and returns to its
        // viewer; creating POSTs a new invoice and clears the form to start over.
        const options = {
            forceFormData: true,
            preserveScroll: true,
            // A safety net: every error returned by the server is stated, even if its field has no
            // place on the screen. Without it the save is refused silently and the employee does
            // not know why.
            onError: (e: Record<string, string>) => {
                setErrors(e);
                const first = Object.values(e)[0];
                toast.error(first ?? 'تعذّر حفظ الفاتورة — راجع البيانات المدخلة');
            },
            onFinish: () => setSubmitting(false),
        };

        if (quoting) {
            const url = quotation!.id ? quotations.update(quotation!.id).url : quotations.store('service').url;
            router.post(url, { ...payload, print, ...(quotation!.id ? { _method: 'put' } : {}) }, options);
        } else if (isEditing && invoice?.id) {
            router.post(service.update(invoice.id).url, { ...payload, _method: 'put' }, options);
        } else {
            router.post(
                service.store().url,
                { ...payload, status, print, quotation_id: converting ? quotation!.id : null },
                { ...options, onSuccess: () => !converting && resetForm() },
            );
        }
    }

    // A single line outside its limits is enough to disable saving — no invoice the server would
    // refuse is sent.
    const hasPriceCapViolation = isEmployee && cart.some((l) => isLineOverPriceCap(l) || isLineUnderPriceFloor(l, vatPct));

    const showResults = searchFocused && search.trim() !== '';

    const breadcrumbs: BreadcrumbItem[] = quotation
        ? [
              { title: 'عروض الأسعار', href: quotations.index().url },
              { title: quotation.number ?? 'عرض سعر خدمات جديد', href: service.quotation(quotation.id ?? undefined).url },
          ]
        : isEditing
          ? [
                { title: 'الفواتير', href: '/invoices' },
                { title: `تعديل ${invoice!.invoiceNumber}`, href: service.edit(invoice!.id!).url },
            ]
          : [
                { title: 'نقطة البيع', href: service.create().url },
                { title: 'فاتورة خدمة', href: service.create().url },
            ];

    // The save buttons appear twice: at the bottom of the side column and above the service search
    // (Task 142) — with a long cart the employee does not scroll down on every invoice.
    const saveActions = (full: string) =>
        quoting ? (
            <>
                <Button
                    type="button"
                    className={full}
                    disabled={submitting || cart.length === 0 || hasPriceCapViolation}
                    onClick={() => submit(false)}
                >
                    <Save className="size-4" /> حفظ عرض السعر
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    className={full}
                    disabled={submitting || cart.length === 0 || hasPriceCapViolation}
                    onClick={() => submit(true)}
                >
                    <Printer className="size-4" /> طباعة وحفظ
                </Button>
            </>
        ) : isEditing ? (
            <>
                <Button
                    type="button"
                    className={full}
                    disabled={submitting || cart.length === 0 || hasPriceCapViolation}
                    onClick={() => submit(false)}
                >
                    <Save className="size-4" /> تحديث الفاتورة
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    className={full}
                    disabled={submitting}
                    onClick={() => router.get(`/invoices/service/${invoice!.id}`)}
                >
                    <X className="size-4" /> إلغاء
                </Button>
            </>
        ) : (
            <>
                <Button
                    type="button"
                    className={full}
                    disabled={submitting || cart.length === 0 || hasPriceCapViolation}
                    onClick={() => submit(false)}
                >
                    <Save className="size-4" /> حفظ الفاتورة
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    className={full}
                    disabled={submitting || cart.length === 0 || hasPriceCapViolation}
                    onClick={() => submit(true)}
                >
                    <Printer className="size-4" /> طباعة وحفظ
                </Button>
            </>
        );

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head
                title={
                    quoting
                        ? quotation!.number
                            ? `تعديل عرض السعر ${quotation!.number}`
                            : 'عرض سعر خدمات'
                        : isEditing
                          ? `تعديل فاتورة ${invoice!.invoiceNumber}`
                          : 'نقطة البيع — فاتورة خدمة'
                }
            />
            <Toaster position="top-center" richColors />

            {quotation && (
                <div className="px-4 pt-4">
                    <div className="flex items-start gap-2 rounded-md border border-sky-500/40 bg-sky-500/10 p-3 text-sm text-sky-700 dark:text-sky-400">
                        <Info className="mt-0.5 size-4 shrink-0" />
                        <span>
                            {converting ? (
                                <>
                                    تحويل عرض السعر <span className="font-semibold">{quotation.number}</span> إلى فاتورة — راجع البيانات ثم احفظ
                                    الفاتورة كالمعتاد.
                                </>
                            ) : (
                                <>
                                    {quotation.number ? (
                                        <>
                                            تعديل عرض السعر <span className="font-semibold">{quotation.number}</span>.
                                        </>
                                    ) : (
                                        'عرض سعر جديد.'
                                    )}{' '}
                                    لا يُحتسب في المبيعات ولا العمولات، ولا يُحصَّل عليه دفع.
                                </>
                            )}
                        </span>
                    </div>
                </div>
            )}

            {/* Task 70: a reviewer correcting an employee's invoice before approving it — they are
                told explicitly that the invoice is not theirs and that the edit is recorded. */}
            {isEditing && invoice!.isOwn === false && (
                <div className="px-4 pt-4">
                    <div className="flex items-start gap-2 rounded-md border border-sky-500/40 bg-sky-500/10 p-3 text-sm text-sky-700 dark:text-sky-400">
                        <Info className="mt-0.5 size-4 shrink-0" />
                        <span>
                            تعدّل فاتورة الموظف <span className="font-semibold">{invoice!.employeeName ?? '—'}</span> — تبقى الفاتورة{' '}
                            {invoice!.statusLabel} بعد الحفظ، وعمولتها تُحتسب له هو، ويُسجَّل التعديل في سجلّ النشاط.
                        </span>
                    </div>
                </div>
            )}

            {/* pb-24 below lg clears the fixed total bar at the bottom. */}
            <div className="grid gap-4 p-4 pb-24 lg:grid-cols-3 lg:pb-4">
                {/* Sidebar — customer, status, coupon, totals, payment, actions.
                    Below lg it follows the cart, so the employee starts on the
                    lines instead of scrolling past every setting first. */}
                <div className="order-2 space-y-4 lg:order-none lg:col-span-1">
                    {/* Customer */}
                    <Card>
                        <CardHeader className="pb-3">
                            <CardTitle className="text-base">العميل</CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-3">
                            <AsyncCombobox<PosCustomer>
                                fetcher={fetchCustomers}
                                value={customerId}
                                selectedLabel={selectedCustomer ? `${selectedCustomer.fullName} — ${selectedCustomer.phone}` : undefined}
                                onChange={(_v, option) => pickCustomer(option?.data ?? null)}
                                sentinel={CUSTOMER_SENTINEL}
                                placeholder="— عميل عابر —"
                                searchPlaceholder="بحث عن عميل (اسم/هاتف)"
                                emptyText="لا يوجد عميل مطابق"
                                triggerClassName="w-full"
                                className="w-[var(--radix-popover-trigger-width)] min-w-56"
                            />

                            {customerId === 'none' && (
                                <>
                                    <p className="text-muted-foreground text-center text-xs">– أو عميل عابر –</p>
                                    <Input value={walkinName} onChange={(e) => setWalkinName(e.target.value)} placeholder="اسم العميل" />
                                    <Input
                                        value={walkinPhone}
                                        onChange={(e) => setWalkinPhone(e.target.value)}
                                        placeholder="رقم الجوال (05XXXXXXXX أو +رمز الدولة)"
                                        inputMode="tel"
                                    />
                                    {errors.walkin_phone && <p className="text-destructive text-xs">{errors.walkin_phone}</p>}
                                    <Input
                                        value={walkinTaxNumber}
                                        onChange={(e) => setWalkinTaxNumber(e.target.value.replace(/[^0-9]/g, ''))}
                                        placeholder="الرقم الضريبي (اختياري — 15 رقماً)"
                                        inputMode="numeric"
                                        maxLength={15}
                                    />
                                    {errors.walkin_tax_number && <p className="text-destructive text-xs">{errors.walkin_tax_number}</p>}
                                </>
                            )}

                            {/* Editing a DUE invoice: let the employee correct the registered
                                customer's details without leaving the screen. */}
                            {isEditing && selectedCustomer && (
                                <div className="space-y-2 border-t pt-3">
                                    <Label className="text-muted-foreground text-xs">بيانات العميل</Label>
                                    <InvoiceCustomerFields
                                        idPrefix="pos-customer"
                                        data={customerEdit}
                                        onChange={(field, value) =>
                                            setCustomerEdit((prev) => ({
                                                ...prev,
                                                [field]: field === 'tax_number' ? value.replace(/[^0-9]/g, '') : value,
                                            }))
                                        }
                                        errors={customerErrors}
                                        disabled={savingCustomer}
                                    />
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={saveCustomer}
                                        disabled={savingCustomer || !customerDetailsChanged}
                                    >
                                        حفظ بيانات العميل
                                    </Button>
                                </div>
                            )}
                        </CardContent>
                    </Card>

                    {/* Status */}
                    {!quoting && (
                        <Card>
                            <CardHeader className="pb-3">
                                <CardTitle className="text-base">حالة الفاتورة</CardTitle>
                            </CardHeader>
                            <CardContent>
                                {/* Editing does not approve: the invoice stays pending until
                                    approved from the review queue — so no switch is shown that is
                                    never sent. */}
                                {isEmployee || isEditing ? (
                                    <div className="rounded-md border border-amber-500/40 bg-amber-500/10 p-3 text-sm text-amber-700 dark:text-amber-400">
                                        {isEditing ? (
                                            <>
                                                تبقى الفاتورة <span className="font-semibold">{invoice!.statusLabel}</span> بعد التعديل.
                                            </>
                                        ) : (
                                            <>
                                                تُحفظ الفاتورة كـ <span className="font-semibold">معلقة</span> ليراجعها المحاسب ويعتمد الدفع.
                                            </>
                                        )}
                                    </div>
                                ) : (
                                    <div className="grid grid-cols-2 gap-2">
                                        <Button type="button" variant={status === 'paid' ? 'default' : 'outline'} onClick={() => setStatus('paid')}>
                                            مدفوع
                                        </Button>
                                        <Button type="button" variant={status === 'due' ? 'default' : 'outline'} onClick={() => setStatus('due')}>
                                            معلق
                                        </Button>
                                    </div>
                                )}
                            </CardContent>
                        </Card>
                    )}

                    {/* Coupon */}
                    <Card>
                        <CardHeader className="pb-3">
                            <CardTitle className="text-base">كوبون خصم</CardTitle>
                        </CardHeader>
                        <CardContent>
                            {appliedCoupon ? (
                                <div className="flex items-center justify-between gap-2 rounded-md border border-green-500/40 bg-green-500/10 p-2">
                                    <span className="flex items-center gap-1 text-sm font-medium text-green-700 dark:text-green-400">
                                        <Tag className="size-4" /> {appliedCoupon.code}
                                    </span>
                                    <button type="button" onClick={removeCoupon} className="text-muted-foreground hover:text-destructive">
                                        <X className="size-4" />
                                    </button>
                                </div>
                            ) : (
                                <div className="flex items-center gap-2">
                                    <Input
                                        value={couponCode}
                                        onChange={(e) => setCouponCode(e.target.value)}
                                        onKeyDown={(e) => e.key === 'Enter' && applyCoupon()}
                                        placeholder="أدخل الكوبون"
                                    />
                                    <Button type="button" variant="outline" onClick={applyCoupon} disabled={couponLoading || !couponCode.trim()}>
                                        تطبيق
                                    </Button>
                                </div>
                            )}
                            {errors.coupon_code && <p className="text-destructive mt-2 text-xs">{errors.coupon_code}</p>}
                        </CardContent>
                    </Card>

                    {/* Loyalty */}
                    {!quoting && loyaltyOn && selectedCustomer && (
                        <Card>
                            <CardHeader className="pb-3">
                                <CardTitle className="flex items-center gap-2 text-base">
                                    <Award className="size-4" /> نقاط الولاء
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-3">
                                <div className="flex items-center justify-between text-sm">
                                    <span className="text-muted-foreground">الفئة</span>
                                    <span className="font-medium">
                                        {selectedCustomer.tierLabel}
                                        {selectedCustomer.tierDiscountPct > 0 && ` — خصم ${selectedCustomer.tierDiscountPct}%`}
                                    </span>
                                </div>
                                <div className="flex items-center justify-between text-sm">
                                    <span className="text-muted-foreground">رصيد النقاط المتاح</span>
                                    <span className="font-medium">{selectedCustomer.availablePoints.toLocaleString('en-US')}</span>
                                </div>
                                {selectedCustomer.reservedPoints > 0 && (
                                    <p className="text-muted-foreground text-xs">
                                        محجوز {selectedCustomer.reservedPoints.toLocaleString('en-US')} نقطة على فواتير لم تُعتمد بعد — الرصيد الكلي{' '}
                                        {selectedCustomer.pointsBalance.toLocaleString('en-US')}.
                                    </p>
                                )}
                                <Input
                                    value={redeemPoints}
                                    onChange={(e) => setRedeemPoints(e.target.value.replace(/[^0-9]/g, ''))}
                                    placeholder={`نقاط للاستبدال (الحد الأدنى ${loyalty.minRedemptionPoints})`}
                                    inputMode="numeric"
                                    disabled={selectedCustomer.availablePoints < loyalty.minRedemptionPoints}
                                />
                                {selectedCustomer.availablePoints < loyalty.minRedemptionPoints ? (
                                    <p className="text-muted-foreground text-xs">الرصيد المتاح أقل من الحد الأدنى للاستبدال.</p>
                                ) : (
                                    pointsDiscount > 0 && (
                                        <>
                                            <p className="text-xs text-green-600 dark:text-green-400">
                                                خصم {formatCurrency(pointsDiscount)} مقابل {Number(redeemPoints).toLocaleString('en-US')} نقطة
                                            </p>
                                            <p className="text-muted-foreground text-xs">تُخصم النقاط من رصيد العميل عند اعتماد الفاتورة.</p>
                                        </>
                                    )
                                )}
                                {errors.redeem_points && <p className="text-destructive text-xs">{errors.redeem_points}</p>}
                            </CardContent>
                        </Card>
                    )}

                    {/* Totals */}
                    <Card>
                        <CardContent className="space-y-2 py-4 text-sm">
                            <div className="flex justify-between">
                                <span className="text-muted-foreground">المجموع الفرعي</span>
                                <span>{formatCurrency(totals.subtotal)}</span>
                            </div>
                            {totals.discounts[0] > 0 && (
                                <div className="flex justify-between text-green-600 dark:text-green-400">
                                    <span>خصم الفئة{selectedCustomer ? ` (${selectedCustomer.tierLabel})` : ''}</span>
                                    <span>−{formatCurrency(totals.discounts[0])}</span>
                                </div>
                            )}
                            {totals.discounts[1] > 0 && (
                                <div className="flex justify-between text-green-600 dark:text-green-400">
                                    <span>خصم الكوبون</span>
                                    <span>−{formatCurrency(totals.discounts[1])}</span>
                                </div>
                            )}
                            {totals.discounts[2] > 0 && (
                                <div className="flex justify-between text-green-600 dark:text-green-400">
                                    <span>خصم المندوب</span>
                                    <span>−{formatCurrency(totals.discounts[2])}</span>
                                </div>
                            )}
                            {totals.discounts[3] > 0 && (
                                <div className="flex justify-between text-green-600 dark:text-green-400">
                                    <span>استبدال النقاط</span>
                                    <span>−{formatCurrency(totals.discounts[3])}</span>
                                </div>
                            )}
                            {totals.discounts[4] > 0 && (
                                <div className="flex justify-between text-green-600 dark:text-green-400">
                                    <span>خصم إضافي</span>
                                    <span>−{formatCurrency(totals.discounts[4])}</span>
                                </div>
                            )}
                            {/* Task 93: delivery is a separate line above VAT — an addition, not a
                                discount, so the customer reads it clearly on their invoice. */}
                            {shipments.length > 0 && (
                                <div className="flex justify-between">
                                    <span className="text-muted-foreground">التوصيل</span>
                                    <span>{shippingAmount > 0 ? formatCurrency(totals.shipping) : 'مجاني'}</span>
                                </div>
                            )}
                            <div className="flex justify-between">
                                <span className="text-muted-foreground">الضريبة ({vatPct}%)</span>
                                <span>{formatCurrency(totals.vatAmount)}</span>
                            </div>
                            <Separator />
                            <div className="flex justify-between text-lg font-bold">
                                <span>الإجمالي (شامل الضريبة)</span>
                                <span>{formatCurrency(totals.total)}</span>
                            </div>
                            {agentRebate > 0 && (
                                <div className="text-muted-foreground flex justify-between text-xs">
                                    <span>عمولة المندوب المرتجعة</span>
                                    <span>{formatCurrency(agentRebate)}</span>
                                </div>
                            )}
                            {lineAgentsCommission > 0 && (
                                <div className="text-muted-foreground flex justify-between text-xs">
                                    <span>عمولات أصحاب العمولة (البنود)</span>
                                    <span>{formatCurrency(lineAgentsCommission)}</span>
                                </div>
                            )}
                            {materialsTotal > 0 && (
                                <div className="text-muted-foreground flex justify-between text-xs">
                                    <span>تكلفة الخامات (لا تُحتسب على العميل)</span>
                                    <span>{formatCurrency(materialsTotal)}</span>
                                </div>
                            )}
                            <div className="text-muted-foreground flex justify-between text-xs">
                                <span>عمولة الموظف (تقديري)</span>
                                <span>{formatCurrency(commission)}</span>
                            </div>
                        </CardContent>
                    </Card>

                    {materialsShortfall.length > 0 && (
                        <div className="flex items-start gap-2 rounded-lg border border-amber-500/40 bg-amber-500/10 p-3 text-xs text-amber-700 dark:text-amber-400">
                            <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                            <div className="space-y-0.5">
                                <p className="font-medium">المخزون قد لا يكفي خامات هذه الفاتورة</p>
                                {materialsShortfall.map((row) => (
                                    <p key={row.name}>
                                        {row.name}: مطلوب {formatQty(row.required)} — المتاح {formatQty(row.available)} {row.unitName ?? ''}
                                        {row.reserved > 0 && ` (محجوز لدى الفرع ${formatQty(row.reserved)} لفواتير غير مسدّدة)`}
                                    </p>
                                ))}
                            </div>
                        </div>
                    )}

                    {/* Invoice-level note — printed under the whole lines table,
                        unlike the per-line detail edited inside each cart row. */}
                    <Card>
                        <CardContent className="space-y-1.5 py-4">
                            <Label htmlFor="invoice-notes" className="text-sm">
                                ملاحظات للعميل (اختياري)
                            </Label>
                            <textarea
                                id="invoice-notes"
                                rows={2}
                                maxLength={1000}
                                value={notes}
                                onChange={(e: React.ChangeEvent<HTMLTextAreaElement>) => setNotes(e.target.value)}
                                placeholder="ملاحظة تخص الفاتورة كاملة — مثال: التسليم بعد 3 أيام عمل"
                                className="border-input bg-background ring-offset-background placeholder:text-muted-foreground focus-visible:ring-ring flex min-h-[56px] w-full rounded-md border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50"
                            />
                            <p className="text-muted-foreground text-xs">تُطبع أسفل جدول البنود في الفاتورة.</p>
                            {errors.notes && <p className="text-destructive text-xs">{errors.notes}</p>}

                            {/* Task 95: the internal note — execution instructions or an alert for
                                the accountant. The server removes it from the print payload, so it
                                does not reach the customer by viewing the page source. */}
                            {!quoting && (
                                <div className="mt-4 space-y-1.5 border-t pt-4">
                                    <Label htmlFor="invoice-internal-notes" className="flex items-center gap-1.5 text-sm">
                                        <Lock className="size-3.5" aria-hidden />
                                        ملاحظات داخلية (لا تظهر للعميل)
                                    </Label>
                                    <textarea
                                        id="invoice-internal-notes"
                                        rows={2}
                                        maxLength={1000}
                                        value={internalNotes}
                                        onChange={(e: React.ChangeEvent<HTMLTextAreaElement>) => setInternalNotes(e.target.value)}
                                        placeholder="تعليمات التنفيذ أو تنبيه للمحاسب — لا تُطبع في الفاتورة"
                                        className="border-input bg-background ring-offset-background placeholder:text-muted-foreground focus-visible:ring-ring flex min-h-[56px] w-full rounded-md border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50"
                                    />
                                    <p className="text-muted-foreground text-xs">يراها الموظفون والإدارة فقط، ولا تظهر في أي ورقة طباعة.</p>
                                    {errors.internal_notes && <p className="text-destructive text-xs">{errors.internal_notes}</p>}
                                </div>
                            )}
                        </CardContent>
                    </Card>

                    {/* Payment method */}
                    {!quoting && (
                        <Card>
                            <CardHeader className="pb-3">
                                <CardTitle className="text-base">
                                    طريقة الدفع{' '}
                                    {isEmployee ? (
                                        <span className="text-muted-foreground text-sm font-normal">(اختياري)</span>
                                    ) : (
                                        <span className="text-destructive">*</span>
                                    )}
                                </CardTitle>
                            </CardHeader>
                            <CardContent>
                                {paymentMethods.length === 0 ? (
                                    <p className={isEmployee ? 'text-muted-foreground text-sm' : 'text-destructive text-sm'}>
                                        {isEmployee
                                            ? 'لا توجد طرق دفع مفعّلة لهذا الفرع — تُحفظ الفاتورة معلّقة ويحدّدها المحاسب عند الاعتماد.'
                                            : 'لا توجد طرق دفع مفعّلة لهذا الفرع — أضف طريقة دفع من الإعدادات قبل إصدار الفواتير.'}
                                    </p>
                                ) : (
                                    <div className="space-y-3">
                                        <div className="grid grid-cols-2 gap-2">
                                            {paymentMethods.map((m) => (
                                                <Button
                                                    key={m.id}
                                                    type="button"
                                                    variant={paymentMethodId === m.id ? 'default' : 'outline'}
                                                    onClick={() => {
                                                        setReceipts([]);
                                                        setPaymentMethodId((prev) => (prev === m.id ? null : m.id));
                                                    }}
                                                >
                                                    {m.name}
                                                </Button>
                                            ))}
                                        </div>

                                        {requiresReceipt && <ReceiptField id="receipt" onChange={setReceipts} error={receiptError(errors)} />}
                                    </div>
                                )}
                                {errors.payment_method_id && <p className="text-destructive mt-2 text-xs">{errors.payment_method_id}</p>}
                            </CardContent>
                        </Card>
                    )}

                    {/* The work's delivery date — next to the payment method, displayed DD/MM/YYYY
                        and stored YYYY-MM-DD HH:MM. No date before today is accepted. */}
                    <Card>
                        <CardHeader className="pb-3">
                            <CardTitle className="flex items-center gap-2 text-base">
                                <CalendarClock className="size-4" /> موعد تسليم العمل
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-2">
                            <div className="grid grid-cols-2 gap-2">
                                <div className="space-y-1">
                                    <Label htmlFor="delivery-date" className="text-muted-foreground text-xs">
                                        التاريخ
                                    </Label>
                                    <Input
                                        id="delivery-date"
                                        type="date"
                                        min={todayIso()}
                                        value={deliveryDate}
                                        onChange={(e) => {
                                            setDeliveryDate(e.target.value);
                                            // A date without a time is vague — midday is suggested
                                            // and stays editable.
                                            if (e.target.value && !deliveryTime) setDeliveryTime('12:00');
                                            if (!e.target.value) setDeliveryTime('');
                                        }}
                                        className="h-9"
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="delivery-time" className="text-muted-foreground text-xs">
                                        الوقت
                                    </Label>
                                    <Input
                                        id="delivery-time"
                                        type="time"
                                        value={deliveryTime}
                                        onChange={(e) => setDeliveryTime(e.target.value)}
                                        disabled={!deliveryDate}
                                        className="h-9"
                                    />
                                </div>
                            </div>

                            {deliveryAt ? (
                                <div className="flex items-center justify-between gap-2">
                                    <p className="text-sm font-medium" dir="ltr">
                                        {formatDateTimeNumeric(deliveryAt.replace(' ', 'T'))}
                                    </p>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setDeliveryDate('');
                                            setDeliveryTime('');
                                        }}
                                        className="text-muted-foreground hover:text-destructive text-xs"
                                    >
                                        مسح الموعد
                                    </button>
                                </div>
                            ) : (
                                <p className="text-muted-foreground text-xs">اختياري — يظهر في الفاتورة ويُذكَّر به الموظف قبل الموعد بيوم.</p>
                            )}
                            {errors.delivery_at && <p className="text-destructive text-xs">{errors.delivery_at}</p>}
                        </CardContent>
                    </Card>

                    {/* Task 93 — delivery: shipping the order to the customer. Not to be confused
                        with the delivery date card above, which is when the work is picked up from
                        the branch. Task 170: several deliveries on a single invoice instead of two
                        invoices. */}
                    <Card>
                        <CardHeader className="pb-3">
                            <CardTitle className="text-base">التوصيل</CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-3">
                            {shipments.map((shipment, index) => (
                                <ShipmentFields
                                    key={shipment.key}
                                    draft={shipment}
                                    index={index}
                                    customer={selectedCustomer}
                                    providers={shippingProviders}
                                    zones={shippingZones}
                                    canEditFee={canEditShippingFee}
                                    errors={errors}
                                    onChange={(next) => updateShipment(shipment.key, next)}
                                    onRemove={() => setShipments((list) => list.filter((s) => s.key !== shipment.key))}
                                />
                            ))}
                            {errors.shipments && <p className="text-destructive text-xs">{errors.shipments}</p>}
                            <Button
                                type="button"
                                variant="outline"
                                className="h-11 w-full md:h-9"
                                onClick={() => setShipments((list) => [...list, newShipment(selectedCustomer)])}
                            >
                                <Plus className="size-4" /> {shipments.length === 0 ? 'إضافة توصيل' : 'طلب توصيل آخر'}
                            </Button>
                        </CardContent>
                    </Card>

                    {/* The helpers: an employee who helped with the work takes their own rate on
                        their share, and the share is carved out of the invoice owner's commission
                        base. */}
                    {helperOptions.length > 0 && (
                        <Card>
                            <CardHeader className="pb-3">
                                <CardTitle className="text-base">المساعدون</CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-3">
                                {helpers.map((helper, index) => (
                                    <div key={index} className="space-y-2 rounded-md border p-3">
                                        <div className="flex items-center gap-2">
                                            <Combobox
                                                options={helperOptions.map((u) => ({ value: String(u.id), label: u.name }))}
                                                value={helper.userId ? String(helper.userId) : undefined}
                                                onChange={(v) => updateHelper(index, { userId: Number(v) })}
                                                placeholder="اختر الموظف"
                                                searchPlaceholder="ابحث باسم الموظف..."
                                                className="w-72"
                                                triggerClassName="h-11 flex-1 md:h-9"
                                            />
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                aria-label="حذف المساعد"
                                                onClick={() => setHelpers((list) => list.filter((_, i) => i !== index))}
                                            >
                                                <X className="size-4" />
                                            </Button>
                                        </div>
                                        <Combobox
                                            options={services.map((s) => ({ value: String(s.id), label: s.name }))}
                                            value={helper.branchServiceId ? String(helper.branchServiceId) : undefined}
                                            onChange={(v) => updateHelper(index, { branchServiceId: Number(v) })}
                                            placeholder="الخدمة التي ساعد فيها"
                                            searchPlaceholder="ابحث باسم الخدمة..."
                                            className="w-80"
                                            triggerClassName="h-11 w-full md:h-9"
                                        />
                                        <div className="flex gap-2">
                                            <Select
                                                value={helper.shareType}
                                                onValueChange={(v) => updateHelper(index, { shareType: v as InvoiceHelper['shareType'] })}
                                            >
                                                <SelectTrigger className="h-11 w-32 md:h-9">
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="amount">مبلغ (ر.س)</SelectItem>
                                                    <SelectItem value="percentage">نسبة %</SelectItem>
                                                </SelectContent>
                                            </Select>
                                            <DraftNumberInput
                                                min={0}
                                                max={helper.shareType === 'percentage' ? 100 : undefined}
                                                step="0.01"
                                                className="h-11 flex-1 md:h-9"
                                                value={helper.shareValue}
                                                onValueChange={(value) => updateHelper(index, { shareValue: Math.max(0, value) })}
                                            />
                                        </div>
                                    </div>
                                ))}
                                {Object.entries(errors)
                                    .filter(([key]) => key.startsWith('helpers'))
                                    .map(([key, message]) => (
                                        <p key={key} className="text-destructive text-xs">
                                            {message}
                                        </p>
                                    ))}
                                {helpers.length > 0 && (
                                    <p className="text-muted-foreground text-xs">
                                        حصص المساعدين {formatCurrency(helpersShare)} صافية من الضريبة — تُخصم من أساس عمولة صاحب الفاتورة.
                                    </p>
                                )}
                                <Button
                                    type="button"
                                    variant="outline"
                                    className="h-11 w-full md:h-9"
                                    onClick={() =>
                                        setHelpers((list) => [...list, { userId: 0, branchServiceId: 0, shareType: 'amount', shareValue: 0 }])
                                    }
                                >
                                    <Plus className="size-4" /> إضافة مساعد
                                </Button>
                            </CardContent>
                        </Card>
                    )}

                    {/* Actions */}
                    <div className="space-y-2">{saveActions('w-full')}</div>
                </div>

                {/* Main — search + line editor */}
                <div className="order-1 space-y-4 lg:order-none lg:col-span-2">
                    <div className="flex gap-2">{saveActions('flex-1')}</div>
                    <div className="relative">
                        <Search className="text-muted-foreground absolute top-1/2 right-3 size-4 -translate-y-1/2" />
                        <Input
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            onFocus={() => setSearchFocused(true)}
                            onBlur={() => setTimeout(() => setSearchFocused(false), 150)}
                            onKeyDown={(e) => {
                                if (e.key !== 'Enter') return;
                                e.preventDefault();
                                if (filteredServices[0]) addService(filteredServices[0]);
                            }}
                            placeholder="بحث بالاسم أو الباركود أو SKU..."
                            className="pr-9"
                        />
                        {showResults && (
                            <div className="bg-popover absolute z-20 mt-1 w-full overflow-hidden rounded-md border shadow-md">
                                {filteredServices.length === 0 ? (
                                    <p className="text-muted-foreground p-3 text-center text-sm">لا توجد خدمات مطابقة</p>
                                ) : (
                                    filteredServices.map((s) => (
                                        // The star here is as in the grid: it favorites the service
                                        // without adding it to the cart, and the list stays open so
                                        // the favorited row moves to the top of the results.
                                        <div key={s.id} className="relative">
                                            <button
                                                type="button"
                                                onMouseDown={(e) => e.preventDefault()}
                                                onClick={() => addService(s)}
                                                className="hover:bg-accent flex w-full items-center justify-between gap-2 p-3 pe-11 text-right text-sm transition"
                                            >
                                                <div className="min-w-0">
                                                    <p className="truncate font-medium">{s.name}</p>
                                                    <p className="text-muted-foreground text-xs">
                                                        {joinMeta([s.sku, `عمولة ${commissionLabel(s)}`])}
                                                    </p>
                                                </div>
                                                <ProductStock service={s} />
                                            </button>
                                            <FavoriteStar
                                                isFavorite={favoriteIds.includes(s.id)}
                                                onToggle={() => toggleFavorite(s.id)}
                                                className="end-2 top-1/2 -translate-y-1/2"
                                            />
                                        </div>
                                    ))
                                )}
                            </div>
                        )}
                    </div>

                    {services.length > 0 && (
                        <Card>
                            <CardHeader className="pb-3">
                                <CardTitle className="text-base">الخدمات المتاحة</CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-3">
                                {/* Task 76: favorites at the top of the list — and a service does not repeat in both sections. */}
                                {favoriteServices.length > 0 && (
                                    <div className="space-y-2">
                                        <p className="text-muted-foreground flex items-center gap-1.5 text-xs font-medium">
                                            <Star className="size-3.5 fill-amber-400 text-amber-400" />
                                            المفضّلة
                                        </p>
                                        <div className="grid max-h-40 grid-cols-2 gap-2 overflow-y-auto sm:grid-cols-3">
                                            {favoriteServices.map((s) => (
                                                <ServiceTile
                                                    key={s.id}
                                                    service={s}
                                                    isFavorite
                                                    onPick={() => addService(s)}
                                                    onToggleFavorite={() => toggleFavorite(s.id)}
                                                />
                                            ))}
                                        </div>
                                    </div>
                                )}

                                {/* Products sold as services are in their own tab; without products the grid stays as it was. */}
                                {productServices.length > 0 ? (
                                    <Tabs defaultValue="services">
                                        <TabsList>
                                            <TabsTrigger value="services">الخدمات</TabsTrigger>
                                            <TabsTrigger value="products">المنتجات</TabsTrigger>
                                        </TabsList>
                                        <TabsContent value="services">{renderTiles(otherServices)}</TabsContent>
                                        <TabsContent value="products">
                                            {openCategory ? (
                                                <div className="space-y-2">
                                                    <div className="flex items-center gap-2">
                                                        <Button type="button" variant="ghost" size="sm" onClick={() => setOpenCategory(null)}>
                                                            <ArrowRight className="size-4" />
                                                            رجوع
                                                        </Button>
                                                        <span className="text-sm font-medium">{openCategory}</span>
                                                    </div>
                                                    {renderTiles(productServices.filter((s) => s.productCategory === openCategory))}
                                                </div>
                                            ) : (
                                                renderTiles(
                                                    productServices.filter((s) => (productCategoryCounts.get(s.productCategory ?? '') ?? 0) < 2),
                                                    [...productCategoryCounts]
                                                        .filter(([, count]) => count > 1)
                                                        .map(([name, count]) => (
                                                            <button
                                                                key={`category-${name}`}
                                                                type="button"
                                                                onClick={() => setOpenCategory(name)}
                                                                className="hover:bg-accent flex w-full flex-col items-start gap-1 rounded-lg border border-dashed p-3 text-right text-sm transition"
                                                            >
                                                                <span className="flex items-center gap-1.5 font-medium">
                                                                    <Folder className="text-muted-foreground size-4 shrink-0" />
                                                                    <span className="line-clamp-2">{name}</span>
                                                                </span>
                                                                <span className="text-muted-foreground text-xs">{count} منتجات</span>
                                                            </button>
                                                        )),
                                                )
                                            )}
                                        </TabsContent>
                                    </Tabs>
                                ) : (
                                    otherServices.length > 0 && (
                                        <div className="space-y-2">
                                            {favoriteServices.length > 0 && <p className="text-muted-foreground text-xs font-medium">كل الخدمات</p>}
                                            {renderTiles(otherServices)}
                                        </div>
                                    )
                                )}
                            </CardContent>
                        </Card>
                    )}

                    <Card className="min-h-[24rem]">
                        <CardContent className="py-4">
                            <PosCartTable
                                lines={cart}
                                itemLabel="الخدمة / المنتج"
                                getLineImage={(line) => services.find((s) => s.id === line.branchServiceId)?.imageUrl ?? null}
                                emptyHint="ابحث عن خدمة أو أضف سطر يدوي"
                                error={cartError}
                                isLineSelectable={(line) => (line.isManual && !line.branchServiceId) || changingServiceKey === line.key}
                                renderLineSelect={(line) => (
                                    // Task 165: the service list is long — it is searched by typing
                                    // the name.
                                    <Combobox
                                        options={services.map((s) => ({
                                            value: String(s.id),
                                            label: `${s.name} — عمولة ${commissionLabel(s)}`,
                                        }))}
                                        value={line.branchServiceId ? String(line.branchServiceId) : ''}
                                        onChange={(v) => {
                                            setChangingServiceKey(null);
                                            // Choosing the same service again cancels the change
                                            // and does not touch the line.
                                            if (v && Number(v) !== line.branchServiceId) selectLineService(line, Number(v));
                                        }}
                                        placeholder="اختر خدمة"
                                        searchPlaceholder="ابحث باسم الخدمة..."
                                        className="w-80"
                                        triggerClassName="h-11 w-full md:h-8"
                                    />
                                )}
                                renderLineMeta={(line) => {
                                    const parts: React.ReactNode[] = [`عمولة ${commissionLabel(line)}`];
                                    const service = services.find((s) => s.id === line.branchServiceId);

                                    if (isMeasured(line.pricingType)) parts.push(pricingTypeLabel(line.pricingType));

                                    // Task 241: the tier the quantity reached and its price — and
                                    // all of them on hover (279).
                                    parts.push(priceTierMeta(line.priceTiers, lineUnits(line)));

                                    // Only the employee is bound by the two limits, so they are not
                                    // shown to anyone else.
                                    if (isEmployee) {
                                        const unit = isMeasured(line.pricingType) ? ' للمتر' : '';

                                        if (line.maxSellingPrice !== null && line.maxSellingPrice > 0) {
                                            parts.push(`أعلى سعر للبيع ${formatCurrency(line.maxSellingPrice)}${unit}`);
                                        }

                                        // The floor is shown before they get it wrong, not after —
                                        // and it includes VAT, in the terms of the field they will
                                        // type in.
                                        const floor = linePriceFloor(line, vatPct);

                                        if (floor > 0) {
                                            parts.push(`أقل سعر للبيع ${formatCurrency(floor)}${unit}`);
                                        }
                                    }

                                    return (
                                        <>
                                            {joinMeta(parts)}
                                            {/* Task 307: the balance, and the other branches' on hover. */}
                                            {service?.productId && (
                                                <span className="ms-2">
                                                    <ProductStock service={service} />
                                                </span>
                                            )}
                                            {canChangeService && line.branchServiceId && (
                                                <button
                                                    type="button"
                                                    className="text-primary ms-2 underline-offset-2 hover:underline"
                                                    onClick={() => setChangingServiceKey(line.key)}
                                                >
                                                    تغيير
                                                </button>
                                            )}
                                        </>
                                    );
                                }}
                                // Even a square meter line's price is editable: the dimensions fill
                                // the field and the cashier types over it when another price is
                                // agreed.
                                isPriceEditable={() => true}
                                getPriceError={priceBoundError}
                                // A meter line: the number in this column is the meter price, not
                                // the piece price.
                                getPriceHint={(line) => (isMeasured(line.pricingType) ? meterLabel(line.pricingType) : null)}
                                getMaxDiscount={(line) => (line.maxDiscountPct > 0 ? line.maxDiscountPct : 100)}
                                getLineTotal={lineTotal}
                                onTotalChange={setLineTotal}
                                // A meter line without dimensions has no units to divide by, so no
                                // total is typed in it yet.
                                isTotalEditable={(line) => lineUnits(line) > 0}
                                onQtyChange={changeQty}
                                onPriceChange={(line, price) => updateLine(line.key, { unitPrice: price })}
                                onDiscountChange={setDiscount}
                                onRemove={removeLine}
                                onDuplicate={duplicateLine}
                                onAddManual={addManualLine}
                                // A meter line without dimensions has no total — it opens when
                                // added so the cashier does not search for the width and height
                                // fields.
                                isLineDetailsInitiallyOpen={(line) => isMeasured(line.pricingType) && !lineHasSize(line)}
                                renderLineSummary={(line) => {
                                    if (!line.branchServiceId) return null;
                                    const measured = isMeasured(line.pricingType);
                                    const isLinear = line.pricingType === 'linear';
                                    const hasDimensions = lineHasSize(line);
                                    const materials = lineMaterialsTotal(line);
                                    const note = line.notes.trim();
                                    // The material cost is typed here, not in the service
                                    // definition — it is stated on the collapsed bar because the
                                    // field itself is inside the panel, so the employee is not
                                    // asked to open every line to learn that there is something to
                                    // type in it.
                                    const needsMaterialsCost = lineMaterialsCostMissing(line);

                                    if (!measured && line.agents.length === 0 && materials <= 0 && !note && !needsMaterialsCost) return null;

                                    return (
                                        <>
                                            {measured &&
                                                (hasDimensions ? (
                                                    <LineChip>
                                                        <Ruler className="size-3" />
                                                        {isLinear ? `${line.widthCm} سم` : `${line.widthCm}×${line.heightCm} سم`} —{' '}
                                                        {round2(lineAreaSqm(line))} {unitSuffix(line.pricingType)}
                                                    </LineChip>
                                                ) : (
                                                    <LineChip tone="warning">
                                                        <Ruler className="size-3" /> {isLinear ? 'أدخل الطول' : 'أدخل الأبعاد'}
                                                    </LineChip>
                                                ))}

                                            {line.agents.length > 0 && (
                                                <LineChip tone="info">
                                                    <BadgePercent className="size-3" /> عمولة {formatCurrency(lineAgentsTotal(line, vatPct, agents))}
                                                </LineChip>
                                            )}

                                            {materials > 0 && (
                                                <LineChip>
                                                    <Package className="size-3" /> خامات {formatCurrency(materials)}
                                                </LineChip>
                                            )}

                                            {needsMaterialsCost && (
                                                <LineChip tone="warning">
                                                    <Package className="size-3" /> تكلفة الخامات تُحدَّد هنا
                                                </LineChip>
                                            )}

                                            {note && (
                                                <LineChip>
                                                    <StickyNote className="size-3 shrink-0" />
                                                    <span className="truncate">{note}</span>
                                                </LineChip>
                                            )}
                                        </>
                                    );
                                }}
                                renderLineDetails={(line) => {
                                    if (!line.branchServiceId) return null;
                                    const measured = isMeasured(line.pricingType);
                                    const isLinear = line.pricingType === 'linear';

                                    return (
                                        <>
                                            {measured && (
                                                <LineSection
                                                    // Task 80: linear is a single dimension — it asks
                                                    // for the length alone, and the length stays saved
                                                    // in widthCm as the server reads it.
                                                    title={isLinear ? 'طول القطعة' : 'مقاس القطعة'}
                                                    // The price here is the measuring unit's price, not
                                                    // the piece's, so the dimensions multiply it and do
                                                    // not change it; the service's meter price is next
                                                    // to it for comparison.
                                                    aside={`سعر متر الخدمة: ${formatCurrency(line.pricePerSqm)}`}
                                                >
                                                    <div className="grid gap-3 sm:grid-cols-3">
                                                        <LineField label={isLinear ? 'الطول (سم)' : 'العرض (سم)'} htmlFor={`width-${line.key}`}>
                                                            <Input
                                                                id={`width-${line.key}`}
                                                                type="number"
                                                                min={1}
                                                                step="0.1"
                                                                value={line.widthCm ?? ''}
                                                                onChange={(e) =>
                                                                    updateLine(line.key, {
                                                                        widthCm: e.target.value === '' ? null : Math.max(0, Number(e.target.value)),
                                                                    })
                                                                }
                                                                className="h-9 text-center"
                                                                placeholder={isLinear ? '200' : '100'}
                                                            />
                                                        </LineField>
                                                        {!isLinear && (
                                                            <LineField label="الطول (سم)" htmlFor={`height-${line.key}`}>
                                                                <Input
                                                                    id={`height-${line.key}`}
                                                                    type="number"
                                                                    min={1}
                                                                    step="0.1"
                                                                    value={line.heightCm ?? ''}
                                                                    onChange={(e) =>
                                                                        updateLine(line.key, {
                                                                            heightCm:
                                                                                e.target.value === '' ? null : Math.max(0, Number(e.target.value)),
                                                                        })
                                                                    }
                                                                    className="h-9 text-center"
                                                                    placeholder="70"
                                                                />
                                                            </LineField>
                                                        )}
                                                        <LineField
                                                            label={isLinear ? 'سعر المتر الطولي' : 'سعر المتر المربع'}
                                                            htmlFor={`sqm-price-${line.key}`}
                                                        >
                                                            <Input
                                                                id={`sqm-price-${line.key}`}
                                                                type="number"
                                                                min={0}
                                                                step="0.01"
                                                                value={line.unitPrice || ''}
                                                                onChange={(e) =>
                                                                    updateLine(line.key, {
                                                                        unitPrice: e.target.value === '' ? 0 : Math.max(0, Number(e.target.value)),
                                                                    })
                                                                }
                                                                className="h-9 text-center"
                                                                placeholder="0.00"
                                                            />
                                                        </LineField>
                                                    </div>
                                                    {/* The same message the price column shows — cap or
                                                        floor — so no two texts contradict each other on
                                                        one screen. */}
                                                    {(() => {
                                                        const bound = priceBoundError(line);

                                                        return bound ? (
                                                            <p className="text-destructive text-[11px]" title={bound.detail}>
                                                                {bound.text}
                                                            </p>
                                                        ) : null;
                                                    })()}
                                                    {lineHasSize(line) ? (
                                                        <p className={cn(LINE_HINT_CLASS, 'text-[11px]')}>
                                                            {isLinear ? 'الطول' : 'المساحة'} {round2(lineAreaSqm(line))}{' '}
                                                            {unitSuffix(line.pricingType)} × {formatCurrency(line.unitPrice)} للمتر ={' '}
                                                            {formatCurrency(linePiecePrice(line))} للقطعة
                                                            {line.qty > 1 && (
                                                                <>
                                                                    {' '}
                                                                    × {line.qty} = {formatCurrency(round2(lineUnits(line) * line.unitPrice))}
                                                                </>
                                                            )}
                                                            .
                                                            {(line.priceTiers.length > 0
                                                                ? !line.tierPriced
                                                                : line.pricePerSqm > 0 && round2(line.unitPrice) !== round2(line.pricePerSqm)) && (
                                                                <>
                                                                    {' '}
                                                                    <button
                                                                        type="button"
                                                                        onClick={() =>
                                                                            updateLine(
                                                                                line.key,
                                                                                line.priceTiers.length > 0
                                                                                    ? { tierPriced: true }
                                                                                    : { unitPrice: line.pricePerSqm },
                                                                            )
                                                                        }
                                                                        className="text-primary underline underline-offset-2"
                                                                    >
                                                                        استعادة سعر الخدمة
                                                                    </button>
                                                                </>
                                                            )}
                                                        </p>
                                                    ) : (
                                                        <p className="text-[11px] text-amber-700 dark:text-amber-400">
                                                            {isLinear
                                                                ? 'أدخل الطول ليُحتسب إجمالي السطر — السعر أعلاه للمتر الطولي لا للقطعة.'
                                                                : 'أدخل العرض والطول ليُحتسب إجمالي السطر — السعر أعلاه للمتر المربع لا للقطعة.'}
                                                        </p>
                                                    )}
                                                </LineSection>
                                            )}

                                            {/* Task 56: the commission owner moved down here from a
                                                column in the table. Task 251: more than one — a row
                                                for each with their commission's type and value, and
                                                an add agent button after the first. */}
                                            {agents.length > 0 && (
                                                <LineSection
                                                    title="صاحب العمولة"
                                                    aside={line.agents.length > 0 ? 'تُدفع للمندوب لاحقاً — لا تُخصم من العميل' : 'اختياري'}
                                                >
                                                    {line.agents.map((entry) => {
                                                        // Task 153: a commission set by management is not
                                                        // changed by the employee — and the server enforces
                                                        // it too.
                                                        const locked = isEmployee && !!agentTermFor(line.branchServiceId, entry.agentId);
                                                        const id = `${line.key}-${entry.agentId}`;

                                                        return (
                                                            <div
                                                                key={entry.agentId}
                                                                className="grid items-end gap-3 sm:grid-cols-[1fr_1fr_1fr_1fr_auto]"
                                                            >
                                                                <LineField label="المندوب">
                                                                    <LineReadout>
                                                                        {agents.find((a) => a.id === entry.agentId)?.name ?? '—'}
                                                                    </LineReadout>
                                                                </LineField>
                                                                <LineField label={locked ? 'نوع العمولة (محدَّدة من الإدارة)' : 'نوع العمولة'}>
                                                                    <Select
                                                                        disabled={locked}
                                                                        value={entry.type}
                                                                        onValueChange={(v) =>
                                                                            updateLineAgent(line, entry.agentId, {
                                                                                type: v as LineAgentCommissionType,
                                                                            })
                                                                        }
                                                                    >
                                                                        <SelectTrigger className="h-9 w-full">
                                                                            <SelectValue />
                                                                        </SelectTrigger>
                                                                        <SelectContent>
                                                                            <SelectItem value="percentage">نسبة %</SelectItem>
                                                                            <SelectItem value="fixed">مبلغ ثابت</SelectItem>
                                                                            {measured && (
                                                                                <SelectItem value="per_sqm">
                                                                                    لكل {unitSuffix(line.pricingType)}
                                                                                </SelectItem>
                                                                            )}
                                                                        </SelectContent>
                                                                    </Select>
                                                                </LineField>
                                                                <LineField
                                                                    label={
                                                                        entry.type === 'percentage'
                                                                            ? 'النسبة (%)'
                                                                            : entry.type === 'per_sqm'
                                                                              ? `ر.س / ${unitSuffix(line.pricingType)}`
                                                                              : 'المبلغ (ر.س)'
                                                                    }
                                                                    htmlFor={`agent-value-${id}`}
                                                                >
                                                                    <DraftNumberInput
                                                                        id={`agent-value-${id}`}
                                                                        min={0}
                                                                        step="0.01"
                                                                        max={entry.type === 'percentage' ? 100 : undefined}
                                                                        disabled={locked}
                                                                        title={locked ? 'محدَّدة من الإدارة' : undefined}
                                                                        value={entry.value}
                                                                        onValueChange={(value) =>
                                                                            updateLineAgent(line, entry.agentId, { value: Math.max(0, value) })
                                                                        }
                                                                        className="h-9 text-center"
                                                                    />
                                                                </LineField>
                                                                <LineField label="العمولة المحتسبة">
                                                                    <LineReadout tone="info">
                                                                        {formatCurrency(lineAgentCommission(line, entry, vatPct, agents))}
                                                                    </LineReadout>
                                                                </LineField>
                                                                <Button
                                                                    type="button"
                                                                    variant="ghost"
                                                                    size="icon"
                                                                    className="text-muted-foreground hover:text-destructive size-9"
                                                                    aria-label="إزالة المندوب"
                                                                    onClick={() =>
                                                                        updateLine(line.key, {
                                                                            agents: line.agents.filter((e) => e.agentId !== entry.agentId),
                                                                        })
                                                                    }
                                                                >
                                                                    <X className="size-4" />
                                                                </Button>
                                                            </div>
                                                        );
                                                    })}

                                                    {/* Task 247: agents are searched by typing. The chosen one is added as a row and the picker goes back to empty. */}
                                                    {line.agents.length < agents.length && (
                                                        <LineField
                                                            label={line.agents.length === 0 ? 'المندوب' : undefined}
                                                            htmlFor={`line-agent-${line.key}`}
                                                        >
                                                            <Combobox
                                                                id={`line-agent-${line.key}`}
                                                                options={agents
                                                                    .filter((a) => !line.agents.some((e) => e.agentId === a.id))
                                                                    .map((a) => ({ value: String(a.id), label: a.name }))}
                                                                value=""
                                                                onChange={(v) => v && addLineAgent(line, Number(v))}
                                                                placeholder={line.agents.length === 0 ? 'اختر المندوب...' : '+ إضافة مندوب'}
                                                                searchPlaceholder="ابحث باسم المندوب..."
                                                                className="w-64"
                                                                triggerClassName="w-full sm:w-64"
                                                            />
                                                        </LineField>
                                                    )}
                                                </LineSection>
                                            )}

                                            {/* The materials cost — entirely internal: it is not
                                                shown to the customer and does not change the total,
                                                only deducted from the employee's commission base.
                                                That is why the employee does not type it on
                                                themselves (Task 54): it reaches them read-only from
                                                the service definition, and the server ignores what
                                                they send. */}
                                            <LineSection
                                                title={
                                                    canToggleMaterials ? (
                                                        <label className="flex cursor-pointer items-center gap-2" htmlFor={`materials-${line.key}`}>
                                                            <Checkbox
                                                                id={`materials-${line.key}`}
                                                                checked={line.hasMaterials}
                                                                onCheckedChange={(checked) =>
                                                                    updateLine(line.key, { hasMaterials: checked === true })
                                                                }
                                                            />
                                                            <span>تكلفة الخامات</span>
                                                        </label>
                                                    ) : (
                                                        <span>تكلفة الخامات</span>
                                                    )
                                                }
                                                aside={
                                                    canToggleMaterials
                                                        ? `داخلية — ${line.deductMaterials ? 'تُخصم' : 'لا تُخصم'} من عمولة الموظف ولا تظهر للعميل`
                                                        : line.materialsCostIsOpen
                                                          ? 'تُحدَّد لكل فاتورة — اكتب التكلفة الفعلية، واتركها صفراً إن لم تُستهلك خامة'
                                                          : 'تُحدَّد من إدارة الخدمة — للاطّلاع فقط'
                                                }
                                            >
                                                {line.hasMaterials ? (
                                                    <div className="grid gap-3 sm:grid-cols-3">
                                                        <LineField
                                                            label={
                                                                measured ? `التكلفة ${meterLabel(line.pricingType)} (ر.س)` : 'التكلفة للوحدة (ر.س)'
                                                            }
                                                            htmlFor={`materials-cost-${line.key}`}
                                                        >
                                                            {canEditMaterialsCost(line) ? (
                                                                <DraftNumberInput
                                                                    id={`materials-cost-${line.key}`}
                                                                    min={0}
                                                                    step="0.01"
                                                                    value={line.materialsCost}
                                                                    onValueChange={(value) =>
                                                                        updateLine(line.key, { materialsCost: Math.max(0, value) })
                                                                    }
                                                                    className="h-9 text-center"
                                                                />
                                                            ) : (
                                                                <LineReadout>{formatCurrency(line.materialsCost)}</LineReadout>
                                                            )}
                                                        </LineField>
                                                        {/* The title names what is actually multiplied by:
                                                            the measuring units for a service by the meter,
                                                            and the piece count for a per-unit service (Task
                                                            63). */}
                                                        <LineField
                                                            label={
                                                                measured
                                                                    ? `الإجمالي (× ${round2(lineUnits(line))} ${unitSuffix(line.pricingType)})`
                                                                    : `الإجمالي (× ${line.qty})`
                                                            }
                                                        >
                                                            <LineReadout>{formatCurrency(lineMaterialsTotal(line))}</LineReadout>
                                                        </LineField>
                                                    </div>
                                                ) : (
                                                    !canToggleMaterials && <LineHint>لا خامات معرَّفة على هذه الخدمة.</LineHint>
                                                )}
                                            </LineSection>

                                            {/* Free-text detail — printed under the service name on the invoice */}
                                            <LineSection title="تفاصيل إضافية للخدمة (اختياري)" aside={`${line.notes.length}/500`}>
                                                <textarea
                                                    id={`notes-${line.key}`}
                                                    rows={2}
                                                    maxLength={500}
                                                    value={line.notes}
                                                    onChange={(e: React.ChangeEvent<HTMLTextAreaElement>) =>
                                                        updateLine(line.key, { notes: e.target.value })
                                                    }
                                                    placeholder={
                                                        noteExamplesPlaceholder(line.noteExamples) ?? 'مثال: ورق مقوّى 300 جرام — تسليم الخميس'
                                                    }
                                                    className="border-input bg-background ring-offset-background placeholder:text-muted-foreground focus-visible:ring-ring flex min-h-[56px] w-full rounded-md border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50"
                                                />
                                                <LineHint>تُطبع أسفل اسم الخدمة في الفاتورة.</LineHint>
                                            </LineSection>
                                        </>
                                    );
                                }}
                            />
                        </CardContent>
                    </Card>
                </div>
            </div>

            <PosStickyTotalBar
                total={total}
                lineCount={cart.length}
                saveLabel={quoting ? 'حفظ عرض السعر' : isEditing ? 'تحديث الفاتورة' : 'حفظ الفاتورة'}
                disabled={submitting || cart.length === 0 || hasPriceCapViolation}
                onSave={() => submit(false)}
            />
        </AppLayout>
    );
}
