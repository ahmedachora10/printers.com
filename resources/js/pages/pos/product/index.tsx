import { ReceiptField, receiptError } from '@/components/invoices/receipt-field';
import { LineChip, LineField, LineHint, LineReadout, LineSection, PosCartTable } from '@/components/pos/cart-table';
import { joinMeta, priceTierMeta } from '@/components/pos/price-tier-meta';
import { PosStickyTotalBar } from '@/components/pos/sticky-total-bar';
import { AsyncCombobox, type AsyncOption } from '@/components/ui/async-combobox';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Separator } from '@/components/ui/separator';
import { Toaster } from '@/components/ui/sonner';
import AppLayout from '@/layouts/app-layout';
import { invoiceTotals, tierFor } from '@/lib/invoice';
import { formatCurrency, formatQty, searchPosItems } from '@/lib/utils';
import product from '@/routes/pos/product';
import quotations from '@/routes/quotations';
import { type BreadcrumbItem, type SharedData } from '@/types';
import {
    type CartLine,
    type EditProductInvoice,
    type PosAgent,
    type PosCustomer,
    type PosLoyalty,
    type PosPaymentMethod,
    type PosProduct,
    type PosQuotation,
} from '@/types/pos';
import { Head, router, usePage } from '@inertiajs/react';
import { Award, Info, Lock, Printer, Ruler, Save, Search, Tag, X } from 'lucide-react';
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
    products: PosProduct[];
    agents: PosAgent[];
    paymentMethods: PosPaymentMethod[];
    vatPct: number;
    loyalty: PosLoyalty;
    /**
     * Present when the branch manager or super admin reopens an existing invoice for editing — or,
     * without an `id`, seeded from a quotation.
     */
    invoice?: EditProductInvoice;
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

const lineTotal = (line: CartLine) => round2(line.qty * line.unitPrice * (1 - line.discountPct / 100));

/**
 * A line by the meter (square or linear) — its quantity is derived from the dimensions and has no
 * stepper.
 */
const isMeasured = (line: { pricingType: CartLine['pricingType'] }) => line.pricingType !== 'unit';
const isLinear = (line: { pricingType: CartLine['pricingType'] }) => line.pricingType === 'linear';
/** "m²" or "m" next to the number. */
const meterSuffix = (line: { pricingType: CartLine['pricingType'] }) => (isLinear(line) ? 'م' : 'م²');

/** A single piece's measure in meters: the area for square, and the length (widthCm) for linear. */
const pieceMeasure = (line: CartLine) => (isLinear(line) ? (line.widthCm ?? 0) / 100 : ((line.widthCm ?? 0) / 100) * ((line.heightCm ?? 0) / 100));

/**
 * A measured line's dimensions are complete: the length for linear, and the width and height for
 * square.
 */
const hasMeasure = (line: CartLine) => !!line.widthCm && (isLinear(line) || !!line.heightCm);

/**
 * A line's billed quantity — literally matching the server's derivation: a meter line's quantity is
 * its measure × the piece count (rounded before multiplying by the price), and any other's is its
 * piece count.
 */
const derivedQty = (line: CartLine) => (isMeasured(line) ? round2(pieceMeasure(line) * line.pieces) : line.qty);

export default function ProductPos({ products, agents, paymentMethods, vatPct, loyalty, invoice, quotation }: Props) {
    const isEditing = !!invoice?.id;
    // Editing a quotation: the same form without a status, payment or points.
    const quoting = quotation?.mode === 'edit';
    const converting = quotation?.mode === 'convert';
    const breadcrumbs: BreadcrumbItem[] = quotation
        ? [
              { title: 'عروض الأسعار', href: quotations.index().url },
              { title: quotation.number ?? 'عرض سعر منتجات جديد', href: product.quotation(quotation.id ?? undefined).url },
          ]
        : [
              { title: 'نقطة البيع', href: product.create().url },
              isEditing
                  ? { title: `تعديل ${invoice!.invoiceNumber}`, href: product.edit(invoice!.id!).url }
                  : { title: 'فاتورة منتجات', href: product.create().url },
          ];
    const { props } = usePage<SharedData>();
    const [search, setSearch] = useState('');
    const [searchFocused, setSearchFocused] = useState(false);
    // A quotation does not deduct from stock, so its quantities have no ceiling — stock is checked
    // on conversion.
    const stockCap = (p: PosProduct) => (quoting ? null : p.currentStock);
    const [cart, setCart] = useState<CartLine[]>(() => (invoice?.lines ?? []).map((l) => (quoting ? { ...l, maxStock: null } : l)));
    // The chosen customer is held in full (fetched on demand) rather than looked up
    // from a preloaded list, so 10k+ customers never ship to the browser.
    const [selectedCustomer, setSelectedCustomer] = useState<PosCustomer | null>(invoice?.customer ?? null);
    const customerId = selectedCustomer ? String(selectedCustomer.id) : 'none';
    // No agent picker on this screen — the agent comes from the customer's own
    // link and still drives the invoice discount / rebate.
    const [agentId, setAgentId] = useState<string>(invoice?.agentId ? String(invoice.agentId) : 'none');
    const [walkinName, setWalkinName] = useState('');
    const [walkinPhone, setWalkinPhone] = useState('');
    const [status, setStatus] = useState<InvoiceStatus>('paid');
    const [paymentMethodId, setPaymentMethodId] = useState<number | null>(invoice?.paymentMethodId ?? null);
    const [receipts, setReceipts] = useState<File[]>([]);
    const [couponCode, setCouponCode] = useState(invoice?.coupon?.code ?? '');
    const [appliedCoupon, setAppliedCoupon] = useState<AppliedCoupon | null>(invoice?.coupon ?? null);
    const [couponLoading, setCouponLoading] = useState(false);
    const [redeemPoints, setRedeemPoints] = useState(invoice?.pointsRedeemed ? String(invoice.pointsRedeemed) : '');
    // Remark about the whole order, printed under the lines table.
    const [notes, setNotes] = useState(invoice?.notes ?? '');
    // Task 95: an internal note for employees and management — it neither reaches the customer nor
    // is printed.
    const [internalNotes, setInternalNotes] = useState(invoice?.internalNotes ?? '');
    const [submitting, setSubmitting] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const manualSeq = useRef(0);

    useEffect(() => {
        if (props.success) {
            toast.success(props.success as string);
        }
    }, [props.success]);

    // Auto-fill the agent from the chosen customer's link; the cashier can still
    // change or clear it afterwards. Not on the first render of an edit, where
    // both are already seeded from the invoice.
    const skipCustomerEffect = useRef(!!invoice);
    useEffect(() => {
        if (skipCustomerEffect.current) {
            skipCustomerEffect.current = false;
            return;
        }
        setRedeemPoints('');
        setAgentId(selectedCustomer?.agentId ? String(selectedCustomer.agentId) : 'none');
    }, [selectedCustomer]);

    const fetchCustomers = useCallback(fetchCustomerOptions, []);

    const filteredProducts = useMemo(() => searchPosItems(products, search), [products, search]);

    const subtotal = useMemo(() => round2(cart.reduce((sum, l) => sum + lineTotal(l), 0)), [cart]);
    // Task 276: lines touching what the branch's unsettled service invoices reserve — a warning,
    // not a block (answers of 17/12).
    const reservedHits = useMemo(
        () =>
            quoting
                ? []
                : cart.flatMap((l) => {
                      const p = products.find((x) => x.id === l.productId);
                      return p && p.reservedStock > 0 && derivedQty(l) > p.currentStock - p.reservedStock ? [p] : [];
                  }),
        [cart, products, quoting],
    );
    const selectedAgent = useMemo(() => (agentId === 'none' ? null : (agents.find((a) => String(a.id) === agentId) ?? null)), [agentId, agents]);
    const selectedPaymentMethod = useMemo(() => paymentMethods.find((m) => m.id === paymentMethodId) ?? null, [paymentMethods, paymentMethodId]);
    const requiresReceipt = selectedPaymentMethod?.requiresAttachment ?? false;

    // Loyalty benefits apply only to an eligible customer with no agent on the
    // invoice. Pipeline mirrors the server: subtotal → tier → coupon → agent → points.
    const loyaltyOn = loyalty.active && !!selectedCustomer?.loyaltyEligible && agentId === 'none';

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
    const agentDiscount = useMemo(
        () =>
            selectedAgent?.discountMode === 'discount'
                ? round2(
                      Math.min(selectedAgent.discountType === 'fixed' ? selectedAgent.rate : (afterCoupon * selectedAgent.rate) / 100, afterCoupon),
                  )
                : 0,
        [selectedAgent, afterCoupon],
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
    // The extra discount recorded at collection stays when the invoice is edited — like the server.
    const manualDiscount = useMemo(
        () => round2(Math.min(invoice?.manualDiscount ?? 0, afterAgent - pointsDiscount)),
        [invoice?.manualDiscount, afterAgent, pointsDiscount],
    );
    const total = useMemo(() => round2(afterAgent - pointsDiscount - manualDiscount), [afterAgent, pointsDiscount, manualDiscount]);
    // The rebate is earned on the value net of VAT — mirrors the server.
    const netBeforeVat = useMemo(() => round2(total / (1 + vatPct / 100)), [total, vatPct]);
    const vatAmount = useMemo(() => round2(total - netBeforeVat), [total, netBeforeVat]);
    // The breakdown shown to the cashier — the same derivation as the invoice screen and the print.
    const totals = useMemo(
        () =>
            invoiceTotals({
                vatPct,
                vatAmount,
                totalAmount: total,
                discounts: [tierDiscount, couponDiscount, agentDiscount, pointsDiscount, manualDiscount],
            }),
        [vatPct, vatAmount, total, tierDiscount, couponDiscount, agentDiscount, pointsDiscount, manualDiscount],
    );
    const agentRebate = useMemo(
        () =>
            selectedAgent?.discountMode === 'rebate'
                ? round2(
                      Math.min(selectedAgent.discountType === 'fixed' ? selectedAgent.rate : (netBeforeVat * selectedAgent.rate) / 100, netBeforeVat),
                  )
                : 0,
        [selectedAgent, netBeforeVat],
    );

    function addProduct(p: PosProduct) {
        if (!quoting && p.currentStock <= 0) {
            toast.error(`لا يوجد مخزون متاح من "${p.name}"`);
            return;
        }
        setCart((prev) => {
            const existing = prev.find((l) => l.productId === p.id);
            if (existing) {
                // A meter line has its pieces increased, not its quantity — the measure is derived
                // from them.
                if (isMeasured(existing)) {
                    const next = { ...existing, pieces: existing.pieces + 1 };
                    if (derivedQty(next) > p.currentStock) {
                        toast.error(`الكمية القصوى المتاحة من "${p.name}" هي ${formatQty(p.currentStock)} ${meterSuffix(existing)}`);
                        return prev;
                    }
                    return prev.map((l) => (l.productId === p.id ? applyTier({ ...next, qty: derivedQty(next) }) : l));
                }
                if (existing.qty >= p.currentStock) {
                    toast.error(`الكمية القصوى المتاحة من "${p.name}" هي ${formatQty(p.currentStock)}`);
                    return prev;
                }
                return prev.map((l) => (l.productId === p.id ? applyTier({ ...l, qty: l.qty + 1 }) : l));
            }
            return [
                ...prev,
                applyTier({
                    key: `p-${p.id}`,
                    productId: p.id,
                    name: p.name,
                    sku: p.sku,
                    unitPrice: p.sellingPrice,
                    // A meter line starts with zero quantity: there are no dimensions before they
                    // are entered.
                    qty: isMeasured(p) ? 0 : 1,
                    discountPct: 0,
                    maxStock: stockCap(p),
                    unitName: p.unitName,
                    isManual: false,
                    pricingType: p.pricingType,
                    widthCm: null,
                    heightCm: null,
                    pieces: 1,
                    tierPriced: true,
                }),
            ];
        });
        setSearch('');
    }

    function addManualLine() {
        manualSeq.current += 1;
        setCart((prev) => [
            ...prev,
            {
                key: `m-${manualSeq.current}`,
                productId: null,
                name: '',
                sku: '',
                unitPrice: 0,
                qty: 1,
                discountPct: 0,
                maxStock: null,
                unitName: null,
                isManual: true,
                pricingType: 'unit',
                widthCm: null,
                heightCm: null,
                pieces: 1,
            },
        ]);
    }

    /**
     * Task 241: the line quantity's tier fills its price unless the cashier typed one — a
     * suggestion, not a restriction on the accountant.
     */
    function applyTier(line: CartLine): CartLine {
        const tier = line.tierPriced ? tierFor(products.find((p) => p.id === line.productId)?.priceTiers, line.qty) : null;
        return tier ? { ...line, unitPrice: tier.price } : line;
    }

    function updateLine(key: string, patch: Partial<CartLine>) {
        // A price the cashier types stops the tier from filling it; and a change of quantity or
        // dimensions recomputes it.
        const tierPriced = (l: CartLine) => patch.tierPriced ?? ('unitPrice' in patch ? false : l.tierPriced);
        setCart((prev) => prev.map((l) => (l.key === key ? applyTier({ ...l, ...patch, tierPriced: tierPriced(l) }) : l)));
    }

    function selectLineProduct(line: CartLine, productId: number) {
        const p = products.find((x) => x.id === productId);
        if (!p) return;
        updateLine(line.key, {
            productId: p.id,
            name: p.name,
            sku: p.sku,
            unitPrice: p.sellingPrice,
            tierPriced: true,
            maxStock: stockCap(p),
            unitName: p.unitName,
            pricingType: p.pricingType,
            // A product by the meter: the quantity waits for the dimensions; and a product by the
            // piece goes back to its quantity.
            ...(isMeasured(p)
                ? { qty: 0, widthCm: null, heightCm: null, pieces: 1 }
                : {
                      widthCm: null,
                      heightCm: null,
                      qty: line.maxStock !== null && line.qty > p.currentStock ? Math.max(1, p.currentStock) : Math.max(1, line.qty),
                  }),
        });
    }

    function changeQty(line: CartLine, delta: number) {
        const next = line.qty + delta;
        if (next < 1) return;
        if (line.maxStock !== null && next > line.maxStock) {
            toast.error(`الكمية القصوى المتاحة هي ${formatQty(line.maxStock)}`);
            return;
        }
        updateLine(line.key, { qty: next });
    }

    /**
     * Updates a meter line's dimensions or piece count and rederives its quantity with it — the
     * quantity is what is billed and what is deducted from stock, and is not typed by hand on this
     * line.
     */
    function setSqmLine(line: CartLine, patch: Partial<Pick<CartLine, 'widthCm' | 'heightCm' | 'pieces'>>) {
        const next = { ...line, ...patch };
        const qty = derivedQty(next);

        if (line.maxStock !== null && qty > line.maxStock) {
            toast.error(`الكمية القصوى المتاحة هي ${formatQty(line.maxStock)} ${meterSuffix(line)}`);
            return;
        }

        updateLine(line.key, { ...patch, qty });
    }

    /**
     * The total typed and the price derived from it — the reverse of the usual direction. The
     * number the cashier types is what the customer will pay for the line: including VAT and
     * **after** the discount, so the discount percentage is taken out of the divisor to keep the
     * discount as typed. A square meter line's quantity is its area, so a meter price is derived
     * for it. The price is rounded to two decimals like every price.
     */
    function setLineTotal(line: CartLine, total: number) {
        const divisor = line.qty * (1 - line.discountPct / 100);
        if (divisor <= 0) return;
        updateLine(line.key, { unitPrice: round2(total / divisor) });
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
        setWalkinName('');
        setWalkinPhone('');
        setPaymentMethodId(null);
        setReceipts([]);
        setStatus('paid');
        setRedeemPoints('');
        setNotes('');
        setInternalNotes('');
        removeCoupon();
    }

    function submit(print: boolean) {
        if (cart.length === 0) {
            toast.error('أضف منتجاً واحداً على الأقل');
            return;
        }
        if (cart.some((l) => l.isManual && !l.productId)) {
            toast.error('اختر منتجاً لكل سطر يدوي');
            return;
        }
        if (cart.some((l) => isMeasured(l) && !hasMeasure(l))) {
            toast.error('أدخل مقاس كل منتج مسعّر بالمتر');
            return;
        }
        if (!quoting && !paymentMethodId) {
            toast.error('اختر طريقة الدفع قبل حفظ الفاتورة');
            return;
        }
        // An edited invoice that carries a receipt with the same method does not ask for it a
        // second time.
        if (!quoting && requiresReceipt && receipts.length === 0 && !(invoice?.hasReceipt && paymentMethodId === invoice.paymentMethodId)) {
            toast.error('يجب إرفاق إيصال التحويل لطريقة الدفع المحددة');
            return;
        }
        setSubmitting(true);
        setErrors({});
        const url = quoting
            ? quotation!.id
                ? quotations.update(quotation!.id).url
                : quotations.store('product').url
            : isEditing
              ? product.update(invoice!.id!).url
              : product.store().url;
        router.post(
            url,
            {
                // Editing does not change the status, and is sent as a spoofed PUT because the
                // receipt is a file.
                ...(isEditing || (quoting && quotation!.id) ? { _method: 'put' } : quoting ? {} : { status }),
                quotation_id: converting ? quotation!.id : null,
                customer_id: customerId === 'none' ? null : Number(customerId),
                agent_id: agentId === 'none' ? null : Number(agentId),
                walkin_name: customerId === 'none' ? walkinName.trim() || null : null,
                walkin_phone: customerId === 'none' ? walkinPhone.trim() || null : null,
                coupon_code: appliedCoupon?.code ?? null,
                redeem_points: loyaltyOn && Number(redeemPoints) > 0 ? Number(redeemPoints) : null,
                payment_method_id: paymentMethodId,
                receipts,
                print,
                notes: notes.trim() || null,
                internal_notes: internalNotes.trim() || null,
                lines: cart.map((l) => ({
                    product_id: l.productId,
                    name: l.productId ? null : l.name.trim(),
                    // The server derives a square meter line's quantity again from the dimensions;
                    // it is sent here because validation requires it, and what counts is what the
                    // server computes.
                    qty: l.qty,
                    width_cm: isMeasured(l) ? l.widthCm : null,
                    height_cm: isMeasured(l) && !isLinear(l) ? l.heightCm : null,
                    pieces: isMeasured(l) ? l.pieces : null,
                    unit_price: l.unitPrice,
                    discount_pct: l.discountPct,
                })),
            },
            {
                forceFormData: true,
                preserveScroll: true,
                onSuccess: () => !invoice && resetForm(),
                onError: (e) => setErrors(e as Record<string, string>),
                onFinish: () => setSubmitting(false),
            },
        );
    }

    const showResults = searchFocused && search.trim() !== '';

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head
                title={
                    quoting
                        ? quotation!.number
                            ? `تعديل عرض السعر ${quotation!.number}`
                            : 'عرض سعر منتجات'
                        : isEditing
                          ? `تعديل الفاتورة ${invoice!.invoiceNumber}`
                          : 'نقطة البيع — فاتورة منتجات'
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
                                'عرض سعر — لا يُحتسب في المبيعات ولا يخصم من المخزون، ولا يُحصَّل عليه دفع.'
                            )}
                        </span>
                    </div>
                </div>
            )}

            {/* pb-24 below lg clears the fixed total bar at the bottom. */}
            <div className="grid gap-4 p-4 pb-24 lg:grid-cols-3 lg:pb-4">
                {/* Sidebar — customer, status, coupon, totals, payment, actions.
                    Below lg it follows the cart, so the cashier starts on the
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
                                onChange={(_v, option) => {
                                    const picked = option?.data ?? null;

                                    // A customer from another branch was found by their mobile:
                                    // filled in as a walk-in, and saving the invoice links them to
                                    // this branch.
                                    if (picked && !picked.linked) {
                                        setWalkinName(picked.fullName);
                                        setWalkinPhone(picked.phone);
                                        setSelectedCustomer(null);

                                        return;
                                    }

                                    setSelectedCustomer(picked);
                                }}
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
                                </>
                            )}
                        </CardContent>
                    </Card>

                    {/* Status — fixed while editing an existing invoice. */}
                    {!isEditing && !quoting && (
                        <Card>
                            <CardHeader className="pb-3">
                                <CardTitle className="text-base">حالة الفاتورة</CardTitle>
                            </CardHeader>
                            <CardContent>
                                <div className="grid grid-cols-2 gap-2">
                                    <Button type="button" variant={status === 'paid' ? 'default' : 'outline'} onClick={() => setStatus('paid')}>
                                        مدفوع
                                    </Button>
                                    <Button type="button" variant={status === 'due' ? 'default' : 'outline'} onClick={() => setStatus('due')}>
                                        معلق
                                    </Button>
                                </div>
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
                        </CardContent>
                    </Card>

                    {reservedHits.length > 0 && (
                        <div className="flex items-start gap-2 rounded-lg border border-amber-500/40 bg-amber-500/10 p-3 text-xs text-amber-700 dark:text-amber-400">
                            <Info className="mt-0.5 size-4 shrink-0" />
                            <div className="space-y-0.5">
                                {reservedHits.map((p) => (
                                    <p key={p.id}>
                                        «{p.name}»: محجوز لدى الفرع {formatQty(p.reservedStock)} لفواتير خدمات غير مسدّدة — المتاح للبيع{' '}
                                        {formatQty(p.currentStock - p.reservedStock)}
                                    </p>
                                ))}
                            </div>
                        </div>
                    )}

                    {/* Invoice-level note — printed under the whole lines table. */}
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

                            {/* Task 95: an internal note — the server removes it from the print payload. */}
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
                                    طريقة الدفع <span className="text-destructive">*</span>
                                </CardTitle>
                            </CardHeader>
                            <CardContent>
                                {paymentMethods.length === 0 ? (
                                    <p className="text-destructive text-sm">
                                        لا توجد طرق دفع مفعّلة لهذا الفرع — أضف طريقة دفع من الإعدادات قبل إصدار الفواتير.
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

                    {/* Actions */}
                    <div className="space-y-2">
                        <Button type="button" className="w-full" disabled={submitting || cart.length === 0} onClick={() => submit(false)}>
                            <Save className="size-4" /> {quoting ? 'حفظ عرض السعر' : 'حفظ الفاتورة'}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            className="w-full"
                            disabled={submitting || cart.length === 0}
                            onClick={() => submit(true)}
                        >
                            <Printer className="size-4" /> طباعة وحفظ
                        </Button>
                    </div>
                </div>

                {/* Main — search + line editor */}
                <div className="order-1 space-y-4 lg:order-none lg:col-span-2">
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
                                if (filteredProducts[0]) addProduct(filteredProducts[0]);
                            }}
                            placeholder="بحث بالاسم أو الباركود أو SKU..."
                            className="pr-9"
                        />
                        {showResults && (
                            <div className="bg-popover absolute z-20 mt-1 w-full overflow-hidden rounded-md border shadow-md">
                                {filteredProducts.length === 0 ? (
                                    <p className="text-muted-foreground p-3 text-center text-sm">لا توجد منتجات مطابقة</p>
                                ) : (
                                    filteredProducts.map((p) => (
                                        <button
                                            key={p.id}
                                            type="button"
                                            onMouseDown={(e) => e.preventDefault()}
                                            onClick={() => addProduct(p)}
                                            disabled={!quoting && p.currentStock <= 0}
                                            className="hover:bg-accent flex w-full items-center justify-between gap-2 p-3 text-right text-sm transition disabled:opacity-50"
                                        >
                                            <div className="flex min-w-0 items-center gap-2">
                                                {p.imageUrl && (
                                                    <img
                                                        src={p.imageUrl}
                                                        alt=""
                                                        loading="lazy"
                                                        className="size-9 shrink-0 rounded-md border object-cover"
                                                    />
                                                )}
                                                <div className="min-w-0">
                                                    <p className="truncate font-medium">{p.name}</p>
                                                    <p className="text-muted-foreground text-xs">{p.sku}</p>
                                                </div>
                                            </div>
                                            <div className="flex items-center gap-2">
                                                <span className="text-primary font-semibold">
                                                    {formatCurrency(p.sellingPrice)}
                                                    {isMeasured(p) && <span className="text-muted-foreground text-[11px]"> / {meterSuffix(p)}</span>}
                                                </span>
                                                <Badge variant={p.currentStock <= 0 ? 'destructive' : 'secondary'}>
                                                    {formatQty(p.currentStock)}
                                                    {isMeasured(p) && ` ${meterSuffix(p)}`}
                                                </Badge>
                                            </div>
                                        </button>
                                    ))
                                )}
                            </div>
                        )}
                    </div>

                    <Card className="min-h-[24rem]">
                        <CardContent className="py-4">
                            <PosCartTable
                                lines={cart}
                                itemLabel="المنتج"
                                emptyHint="ابحث عن منتج بالـ SKU أو أضف سطر يدوي"
                                error={errors.lines}
                                isLineSelectable={(line) => line.isManual}
                                renderLineSelect={(line) => (
                                    <Select
                                        value={line.productId ? String(line.productId) : ''}
                                        onValueChange={(v) => selectLineProduct(line, Number(v))}
                                    >
                                        <SelectTrigger className="h-11 md:h-8">
                                            <SelectValue placeholder="اختر منتجاً" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {products.map((p) => (
                                                <SelectItem key={p.id} value={String(p.id)} disabled={!quoting && p.currentStock <= 0}>
                                                    {p.name} — {formatCurrency(p.sellingPrice)}
                                                    {isMeasured(p) && ` / ${meterSuffix(p)}`} (متوفر: {formatQty(p.currentStock)})
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                )}
                                getLineImage={(line) => products.find((p) => p.id === line.productId)?.imageUrl ?? null}
                                renderLineMeta={(line) =>
                                    joinMeta([
                                        line.sku,
                                        isMeasured(line) && (isLinear(line) ? 'بالمتر الطولي' : 'بالمتر المربع'),
                                        priceTierMeta(products.find((p) => p.id === line.productId)?.priceTiers, line.qty),
                                    ])
                                }
                                isPriceEditable={(line) => isEditing || line.isManual}
                                getMaxDiscount={() => 100}
                                getLineTotal={lineTotal}
                                onTotalChange={setLineTotal}
                                // A product line's price comes from the product's card, not the
                                // cashier, so its total is not editable either — editing it is
                                // editing the price by another route. That leaves the manual line,
                                // which has a quantity to divide by.
                                isTotalEditable={(line) => (isEditing || line.isManual) && line.qty > 0}
                                // A meter line's quantity is derived from the dimensions, so it has
                                // no stepper.
                                renderQtyControl={(line) =>
                                    isMeasured(line) ? (
                                        <LineReadout tone={line.qty > 0 ? 'info' : 'neutral'}>
                                            {formatQty(line.qty)} {meterSuffix(line)}
                                        </LineReadout>
                                    ) : undefined
                                }
                                onQtyChange={changeQty}
                                onPriceChange={(line, price) => updateLine(line.key, { unitPrice: price })}
                                onDiscountChange={(line, value) => updateLine(line.key, { discountPct: Math.min(100, Math.max(0, value || 0)) })}
                                onRemove={removeLine}
                                onAddManual={addManualLine}
                                // A square meter line has no quantity until its dimensions are
                                // entered — it opens at once so the cashier does not search for the
                                // fields.
                                isLineDetailsInitiallyOpen={(line) => isMeasured(line) && !hasMeasure(line)}
                                renderLineSummary={(line) => {
                                    if (!isMeasured(line)) return null;

                                    return hasMeasure(line) ? (
                                        <LineChip>
                                            <Ruler className="size-3" />
                                            {isLinear(line) ? line.widthCm : `${line.widthCm}×${line.heightCm}`} سم × {line.pieces} ={' '}
                                            {formatQty(line.qty)} {meterSuffix(line)}
                                        </LineChip>
                                    ) : (
                                        <LineChip tone="warning">
                                            <Ruler className="size-3" /> أدخل الأبعاد
                                        </LineChip>
                                    );
                                }}
                                renderLineDetails={(line) => {
                                    if (!isMeasured(line)) return null;

                                    return (
                                        <LineSection title="المقاس" aside={`سعر المتر ${formatCurrency(line.unitPrice)}`}>
                                            <div className="grid gap-3 sm:grid-cols-4">
                                                <LineField label={isLinear(line) ? 'الطول (سم)' : 'العرض (سم)'} htmlFor={`p-width-${line.key}`}>
                                                    <Input
                                                        id={`p-width-${line.key}`}
                                                        type="number"
                                                        min={0}
                                                        step="0.1"
                                                        value={line.widthCm ?? ''}
                                                        onChange={(e) =>
                                                            setSqmLine(line, {
                                                                widthCm: e.target.value === '' ? null : Math.max(0, Number(e.target.value)),
                                                            })
                                                        }
                                                        className="h-9 text-center"
                                                        placeholder="0"
                                                    />
                                                </LineField>
                                                {!isLinear(line) && (
                                                    <LineField label="الطول (سم)" htmlFor={`p-height-${line.key}`}>
                                                        <Input
                                                            id={`p-height-${line.key}`}
                                                            type="number"
                                                            min={0}
                                                            step="0.1"
                                                            value={line.heightCm ?? ''}
                                                            onChange={(e) =>
                                                                setSqmLine(line, {
                                                                    heightCm: e.target.value === '' ? null : Math.max(0, Number(e.target.value)),
                                                                })
                                                            }
                                                            className="h-9 text-center"
                                                            placeholder="0"
                                                        />
                                                    </LineField>
                                                )}
                                                <LineField label="عدد القطع" htmlFor={`p-pieces-${line.key}`}>
                                                    <Input
                                                        id={`p-pieces-${line.key}`}
                                                        type="number"
                                                        min={1}
                                                        step="1"
                                                        value={line.pieces}
                                                        onChange={(e) => setSqmLine(line, { pieces: Math.max(1, Number(e.target.value) || 1) })}
                                                        className="h-9 text-center"
                                                    />
                                                </LineField>
                                                <LineField label={isLinear(line) ? 'الطول المخصوم' : 'المساحة المخصومة'}>
                                                    <LineReadout tone="info">
                                                        {formatQty(line.qty)} {meterSuffix(line)}
                                                    </LineReadout>
                                                </LineField>
                                            </div>
                                            {line.maxStock !== null && (
                                                <LineHint>
                                                    المتاح في المخزون: {formatQty(line.maxStock)} {meterSuffix(line)}
                                                </LineHint>
                                            )}
                                        </LineSection>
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
                saveLabel={quoting ? 'حفظ عرض السعر' : 'حفظ الفاتورة'}
                disabled={submitting || cart.length === 0}
                onSave={() => submit(false)}
            />
        </AppLayout>
    );
}
