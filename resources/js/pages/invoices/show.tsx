import { DataTable, type ColumnDef } from '@/components/data-table';
import { approve as approveExpense, unapprove as unapproveExpense } from '@/actions/App/Http/Controllers/ExpenseController';
import DeliveryBadge from '@/components/invoices/delivery-badge';
import InternalNotesCard from '@/components/invoices/internal-notes-card';
import InvoiceNotes from '@/components/invoices/invoice-notes';
import InvoiceThread from '@/components/invoices/invoice-thread';
import LineInternals from '@/components/invoices/line-internals';
import MaterialsShortageDialog from '@/components/invoices/materials-shortage-dialog';
import { ReceiptField, ReceiptLinks, receiptError } from '@/components/invoices/receipt-field';
import RecordPaymentModal, { type PaymentMethodOption } from '@/components/invoices/record-payment-modal';
import ExpenseFormModal from '@/components/expenses/expense-form-modal';
import { PendingShipments, ShipmentRequestDialog, type ShipmentRequestForm } from '@/components/invoices/shipment-requests';
import RefundFormModal from '@/components/refunds/refund-form-modal';
import RefundReviseDialog, { type RefundRevision } from '@/components/refunds/refund-revise-dialog';
import { CancelSettlementDialog, SettleDeliveryDialog, type SettleTarget } from '@/components/shipping/settle-dialogs';
import ReturnRequestDialogs from '@/components/refunds/return-request-dialogs';
import { Badge, badgeVariants } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Separator } from '@/components/ui/separator';
import { Skeleton } from '@/components/ui/skeleton';
import { Toaster } from '@/components/ui/sonner';
import AppLayout from '@/layouts/app-layout';
import { INVOICE_STATUS_COLORS, formatLineSize, formatLineUnitPrice, invoiceDocumentTitle, invoiceTotals } from '@/lib/invoice';
import { formatCurrency, formatDateTime, formatQty } from '@/lib/utils';
import { updatePaymentMethod as updatePaymentRowMethod } from '@/routes/invoice-payments';
import { updatePaymentMethod as updateInvoicePaymentMethod } from '@/routes/invoices';
import serviceInvoice from '@/routes/invoices/service';
import posProduct from '@/routes/pos/product';
import posService from '@/routes/pos/service';
import quotations from '@/routes/quotations';
import { type BankAccountOption } from '@/types/expense';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { type Invoice, type InvoiceThread as InvoiceThreadData, type InvoicePayment, type PaymentMethodChange } from '@/types/invoice';
import { Deferred, Head, Link, router, usePage } from '@inertiajs/react';
import { BadgePercent, Ban, Bike, Check, CheckCircle2, ChevronLeft, ChevronRight, Coins, CreditCard, HandCoins, PackageCheck, Paperclip, Pencil, Printer, ReceiptText, Undo2, UserPen, Wallet, X } from 'lucide-react';
import { type ComponentProps, useEffect, useState } from 'react';
import { toast } from 'sonner';

interface Props {
    invoice: Invoice;
    paymentMethodOptions: PaymentMethodOption[];
    paymentMethodHistory: PaymentMethodChange[];
    /** Task 100: a service invoice, for whoever sees its thread */
    hasThread: boolean;
    /** Task 219: fromMessages = navigating over the notes list's threads. */
    neighbours: { prevId: number | null; nextId: number | null; fromMessages?: boolean };
    /** Task 149: for whoever records expenses, and on a service invoice alone. */
    expenseForm: Pick<ComponentProps<typeof ExpenseFormModal>, 'categories' | 'bankAccounts' | 'branches' | 'isRequest'> | null;
    /** Delivery after the invoice is approved — for whoever may request it. */
    shipmentForm: ShipmentRequestForm | null;
    /**
     * Task 190: for whoever settles the driver's wage — the settlement expense's categories in the
     * invoice's branch.
     */
    settleForm: { categories: { id: number; name: string }[]; bankAccounts: BankAccountOption[] } | null;
    thread?: InvoiceThreadData | null;
}

type InvoiceLine = Invoice['lines'][number];

const THREAD_SKELETON = <Skeleton className="h-40 w-full" />;

const lineColumns: ColumnDef<InvoiceLine>[] = [
    {
        key: 'name',
        header: 'الصنف',
        className: 'font-medium',
        cell: (line) => (
            <>
                {line.name}
                {line.notes && <span className="text-muted-foreground block text-xs whitespace-pre-line">{line.notes}</span>}
                {line.sku && (
                    <span className="text-muted-foreground block text-xs" dir="ltr">
                        {line.sku}
                    </span>
                )}
                {formatLineSize(line) && <span className="text-muted-foreground block text-xs">الأبعاد: {formatLineSize(line)}</span>}
                {line.lineAgents.map((agent, i) => (
                    <span key={i} className="block text-xs text-sky-700 dark:text-sky-400">
                        صاحب العمولة: {agent.name}
                        {agent.amount > 0 && <> — {formatCurrency(agent.amount)}</>}
                    </span>
                ))}
                <LineInternals line={line} />
            </>
        ),
    },
    {
        key: 'qty',
        header: 'الكمية',
        headerClassName: 'text-center',
        className: 'text-center tabular-nums',
        cell: (line) => formatQty(line.qty),
    },
    {
        key: 'unitPrice',
        header: 'السعر',
        headerClassName: 'text-center',
        className: 'text-center tabular-nums',
        cell: (line) => <span dir="ltr">{formatLineUnitPrice(line)}</span>,
    },
    {
        key: 'discountPct',
        header: 'الخصم',
        headerClassName: 'text-center',
        className: 'text-center tabular-nums',
        cell: (line) => (line.discountPct > 0 ? `${line.discountPct}%` : '—'),
    },
    {
        key: 'subtotal',
        header: 'الإجمالي',
        headerClassName: 'text-end',
        className: 'text-end tabular-nums font-medium',
        cell: (line) => <span dir="ltr">{formatCurrency(line.subtotal)}</span>,
    },
];

function MetaRow({ label, value }: { label: string; value: React.ReactNode }) {
    return (
        <div className="flex items-center justify-between gap-4 py-1">
            <span className="text-muted-foreground text-sm">{label}</span>
            <span className="text-sm font-medium">{value}</span>
        </div>
    );
}

function TotalRow({ label, value, strong = false }: { label: string; value: string; strong?: boolean }) {
    return (
        <div className={`flex items-center justify-between ${strong ? 'text-base font-bold' : 'text-sm'}`}>
            <span className={strong ? '' : 'text-muted-foreground'}>{label}</span>
            <span className="tabular-nums" dir="ltr">
                {value}
            </span>
        </div>
    );
}

export default function InvoiceShow({ invoice, paymentMethodOptions, paymentMethodHistory, hasThread, thread, neighbours, expenseForm, shipmentForm, settleForm }: Props) {
    const { props } = usePage<SharedData>();
    // Task 125: the auditor views the screen and does not print — the print routes are outside
    // their group.
    const canPrint = props.auth.role !== 'auditor';
    const [refundOpen, setRefundOpen] = useState(false);
    const [refundRevision, setRefundRevision] = useState<RefundRevision | null>(null);
    const [expenseOpen, setExpenseOpen] = useState(false);
    const [shipmentOpen, setShipmentOpen] = useState(false);
    const [paymentMode, setPaymentMode] = useState<'payment' | 'discount' | null>(null);
    const [approveOpen, setApproveOpen] = useState(false);
    // The materials shortage text as the server returned it — its presence opens the
    // acknowledgement dialog.
    const [materialsShortage, setMaterialsShortage] = useState<string | null>(null);
    const [approving, setApproving] = useState(false);
    const [returnOpen, setReturnOpen] = useState(false);
    // Cancelling a due one — moved here from the approval queue when it was merged into the invoice
    // list.
    const [cancelOpen, setCancelOpen] = useState(false);
    const [cancelReason, setCancelReason] = useState('');
    const [cancelError, setCancelError] = useState<string | null>(null);
    const [cancelling, setCancelling] = useState(false);
    const [returnReason, setReturnReason] = useState('');
    const [returning, setReturning] = useState(false);
    // Task 185: deciding the return request from the invoice itself.
    const [returnDecision, setReturnDecision] = useState<'approve' | 'reject' | null>(null);
    // Task 190: settling a delivery's driver wage from the invoice, or cancelling it.
    const [settlement, setSettlement] = useState<{ target: SettleTarget; cancel: boolean } | null>(null);
    const [deliverOpen, setDeliverOpen] = useState(false);
    const [delivering, setDelivering] = useState(false);
    // The customer's data and the payment method: what the accountant may correct on an employee's
    // invoice — the full edit screen is not theirs, so the two dialogs are their only door to them.
    const [customerOpen, setCustomerOpen] = useState(false);
    const [customerForm, setCustomerForm] = useState({ full_name: '', phone: '', tax_number: '' });
    const [customerErrors, setCustomerErrors] = useState<Record<string, string | undefined>>({});
    const [savingCustomer, setSavingCustomer] = useState(false);
    const [methodOpen, setMethodOpen] = useState(false);
    // Task 99: the same dialog edits the invoice's method or that of one of its payments — null
    // here means the invoice.
    const [methodPayment, setMethodPayment] = useState<InvoicePayment | null>(null);
    const [methodId, setMethodId] = useState<number | null>(invoice.paymentMethodId);
    const [savingMethod, setSavingMethod] = useState(false);
    const [methodReceipts, setMethodReceipts] = useState<File[]>([]);
    const [methodErrors, setMethodErrors] = useState<Record<string, string | undefined>>({});

    const methodCurrentId = methodPayment ? methodPayment.paymentMethodId : invoice.paymentMethodId;
    const methodExistingReceipts = methodPayment ? methodPayment.receipts : invoice.receipts;

    // A transfer method was chosen and the target carries no receipt yet: the dialog asks for it
    // before saving, and the server refuses without it — so no transfer invoice is approved without
    // proof.
    const methodNeedsReceipt = paymentMethodOptions.find((m) => m.id === methodId)?.requiresAttachment === true;
    const methodReceiptMissing = methodNeedsReceipt && methodExistingReceipts.length === 0 && methodReceipts.length === 0;

    function openMethodDialog(payment: InvoicePayment | null) {
        setMethodPayment(payment);
        setMethodId(payment ? payment.paymentMethodId : invoice.paymentMethodId);
        setMethodReceipts([]);
        setMethodErrors({});
        setMethodOpen(true);
    }

    // The same rule at approval, measured by the invoice's saved method rather than the one chosen
    // in the dialog: the button is disabled and the server refuses. paymentMethodId, not
    // paymentMethod — the latter is a display name that may come from the payments.
    const receiptMissingForApproval =
        paymentMethodOptions.find((m) => m.id === invoice.paymentMethodId)?.requiresAttachment === true && invoice.receipts.length === 0;
    const canApprove = invoice.paymentMethodId !== null && !receiptMissingForApproval;
    const returned = invoice.status === 'returned';
    const statusReason = returned ? invoice.returnReason : invoice.cancellationReason;
    const approveHint = invoice.paymentMethodId === null
        ? 'حدّد طريقة الدفع قبل اعتماد الفاتورة'
        : receiptMissingForApproval
          ? 'أرفق إيصال التحويل قبل اعتماد الفاتورة'
          : 'اعتماد الفاتورة';

    // The prices entered include VAT, so the subtotal and the discounts are shown net of it and the
    // total remains what the customer pays — the same derivation as the print page.
    const totals = invoiceTotals({
        vatPct: invoice.vatPct,
        vatAmount: invoice.vatAmount,
        totalAmount: invoice.totalAmount,
        shippingFee: invoice.shippingFee ?? 0,
        discounts: [invoice.tierDiscountAmount, invoice.couponDiscount, invoice.agentDiscount, invoice.pointsDiscount, invoice.manualDiscount],
    });

    const materialsTotal = invoice.lines.reduce((sum, line) => sum + (line.materialsTotal ?? 0), 0);

    useEffect(() => {
        if (props.success) {
            toast.success(props.success as string);
        }
    }, [props.success]);

    function confirmApprove(confirmedShortage = false) {
        setApproving(true);
        router.patch(serviceInvoice.pay(invoice.id).url, confirmedShortage ? { confirm_materials_shortage: true } : {}, {
            preserveScroll: true,
            // The shortage comes back once under this key; the dialog resubmits with the
            // acknowledgement.
            onError: (errors) => setMaterialsShortage(errors.materials_shortage ?? null),
            onSuccess: () => setMaterialsShortage(null),
            onFinish: () => {
                setApproving(false);
                setApproveOpen(false);
            },
        });
    }

    // "Work delivered" (Task 31): a stamp that touches neither the invoice's amount nor its
    // financial status — a due invoice stays due after its work is delivered.
    function confirmDeliver() {
        setDelivering(true);
        router.post(
            serviceInvoice.deliver(invoice.id).url,
            {},
            {
                preserveScroll: true,
                onError: (e) => toast.error((Object.values(e)[0] as string) ?? 'تعذّر تسجيل تسليم العمل.'),
                onFinish: () => {
                    setDelivering(false);
                    setDeliverOpen(false);
                },
            },
        );
    }

    function openCustomerDialog() {
        setCustomerForm({
            full_name: invoice.customerName ?? '',
            phone: invoice.customerPhone ?? '',
            tax_number: invoice.customerTaxNumber ?? '',
        });
        setCustomerErrors({});
        setCustomerOpen(true);
    }

    // An invoice without a customer has one registered for it by mobile number, and an invoice with
    // a customer has their data corrected in their shared record — both on the same route, and the
    // server tells them apart.
    function saveCustomer() {
        setSavingCustomer(true);
        router.patch(
            serviceInvoice.updateCustomer(invoice.id).url,
            {
                full_name: customerForm.full_name.trim(),
                phone: customerForm.phone.trim(),
                tax_number: customerForm.tax_number.trim(),
            },
            {
                preserveScroll: true,
                onError: (e) => setCustomerErrors(e),
                onSuccess: () => setCustomerOpen(false),
                onFinish: () => setSavingCustomer(false),
            },
        );
    }

    function savePaymentMethod() {
        if (!methodId || methodReceiptMissing) return;
        setSavingMethod(true);
        setMethodErrors({});
        // A POST with `_method` because uploading a file through PATCH does not work in multipart.
        router.post(
            methodPayment
                ? updatePaymentRowMethod(methodPayment.id).url
                : updateInvoicePaymentMethod({ type: invoice.type, id: invoice.id }).url,
            { _method: 'patch', payment_method_id: methodId, receipts: methodReceipts },
            {
                forceFormData: true,
                preserveScroll: true,
                onError: (e) => {
                    setMethodErrors(e);
                    toast.error(e.payment_method_id ?? receiptError(e) ?? 'تعذّر تحديث طريقة الدفع.');
                },
                onSuccess: () => {
                    setMethodReceipts([]);
                    setMethodOpen(false);
                },
                onFinish: () => setSavingMethod(false),
            },
        );
    }

    function confirmReturn() {
        setReturning(true);
        router.post(
            posService.return(invoice.id).url,
            { reason: returnReason.trim() },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setReturnOpen(false);
                    toast.success(invoice.refundableRemaining > 0 ? 'تم رفع طلب الاسترجاع — تحت المراجعة.' : 'تم استرجاع الفاتورة.');
                },
                onError: (e) => {
                    toast.error((Object.values(e)[0] as string) ?? 'تعذّر استرجاع الفاتورة.');
                    setReturning(false);
                    setReturnOpen(false);
                },
                onFinish: () => setReturning(false),
            },
        );
    }

    function confirmCancel() {
        if (cancelReason.trim().length < 3) {
            setCancelError('يجب ذكر سبب الإلغاء.');
            return;
        }
        setCancelling(true);
        router.patch(
            serviceInvoice.cancel(invoice.id).url,
            { reason: cancelReason.trim() },
            {
                preserveScroll: true,
                onError: (e) => setCancelError(e.reason ?? 'تعذّر إلغاء الفاتورة.'),
                onSuccess: () => {
                    setCancelOpen(false);
                    setCancelReason('');
                    setCancelError(null);
                },
                onFinish: () => setCancelling(false),
            },
        );
    }

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'الفواتير', href: '/invoices' },
        { title: invoice.invoiceNumber, href: `/invoices/${invoice.type}/${invoice.id}` },
    ];

    const printBase = `/invoices/${invoice.type}/${invoice.id}/print`;
    const refundPrintLink = (refundId: number, format: 'thermal' | 'a4', icon: React.ReactNode) => (
        <a
            href={`/invoices/${invoice.type}/${invoice.id}/refunds/${refundId}/print?format=${format}`}
            target="_blank"
            rel="noreferrer"
            title={`طباعة إشعار المرتجع — ${format === 'thermal' ? 'حراري' : 'A4'}`}
            className="text-muted-foreground hover:text-foreground"
        >
            {icon}
        </a>
    );
    const neighbourButton = (id: number | null, label: React.ReactNode) =>
        id ? (
            <Button variant="outline" asChild>
                <Link href={`/invoices/${invoice.type}/${id}${neighbours.fromMessages ? '?from=messages' : ''}`}>{label}</Link>
            </Button>
        ) : (
            <Button variant="outline" disabled>
                {label}
            </Button>
        );
    const hasPayments = (invoice.payments?.length ?? 0) > 0;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${invoiceDocumentTitle(invoice)} ${invoice.invoiceNumber}`} />
            <Toaster position="top-center" richColors />

            <div className="p-4 md:p-6">
                <div className="mb-6 flex flex-wrap items-start justify-between gap-4">
                    <div className="min-w-0 space-y-1">
                        <div className="flex flex-wrap items-center gap-2 md:gap-3">
                            <h1 className="text-xl font-bold md:text-2xl" dir="ltr">
                                {invoice.invoiceNumber}
                            </h1>
                            <Badge variant="outline" className={INVOICE_STATUS_COLORS[invoice.status]}>
                                {invoice.statusLabel}
                            </Badge>
                            <Badge variant="secondary">{invoice.typeLabel}</Badge>
                            <Badge variant="outline">{invoiceDocumentTitle(invoice)}</Badge>
                            {invoice.quotationNumber && (
                                <Link
                                    href={quotations.index({ query: { search: invoice.quotationNumber } }).url}
                                    className={badgeVariants({ variant: 'outline' })}
                                >
                                    من عرض السعر {invoice.quotationNumber}
                                </Link>
                            )}
                            {invoice.returnRequest?.status === 'pending' && (
                                <Badge variant="outline" className="border-amber-200 bg-amber-50 text-amber-700">
                                    طلب استرجاع — {invoice.returnRequest.statusLabel}
                                </Badge>
                            )}
                            {/* A delivery fee approved after the invoice's approval and not collected yet. */}
                            {invoice.status === 'paid' && invoice.paymentRemaining > 0 && (
                                <Badge variant="outline" className="border-amber-200 bg-amber-50 text-amber-700">
                                    متبقٍّ {formatCurrency(invoice.paymentRemaining)}
                                </Badge>
                            )}
                            {invoice.isFullyRefunded && invoice.status !== 'returned' && (
                                <Badge variant="outline" className="border-amber-200 bg-amber-50 text-amber-700">
                                    مُرتجعة
                                </Badge>
                            )}
                        </div>
                        {invoice.createdAt && <p className="text-muted-foreground text-sm">{formatDateTime(invoice.createdAt)}</p>}
                    </div>
                    {/* Full-width pairs on a phone; a single inline row once there is room. */}
                    <div className="grid w-full grid-cols-2 gap-2 sm:flex sm:w-auto sm:flex-wrap">
                        {/* Task 147 — navigating between invoices of the same type in creation order. */}
                        {neighbourButton(neighbours.prevId, <><ChevronRight className="size-4" /> {neighbours.fromMessages ? 'الملاحظة السابقة' : 'الفاتورة السابقة'}</>)}
                        {neighbourButton(neighbours.nextId, <>{neighbours.fromMessages ? 'الملاحظة التالية' : 'الفاتورة التالية'} <ChevronLeft className="size-4" /></>)}
                        {/* Task 59: no approval without a payment method, and none for a method that
                            requires an attachment without its receipt. The server refuses both too,
                            so disabling here is clarification, not a guard — and both are remedied
                            from the payment method dialog. */}
                        {invoice.canApprovePayment && (
                            <Button
                                className="bg-emerald-600 text-white hover:bg-emerald-700"
                                disabled={!canApprove}
                                title={approveHint}
                                onClick={() => setApproveOpen(true)}
                            >
                                <CheckCircle2 className="size-4" /> اعتماد الفاتورة
                            </Button>
                        )}
                        {invoice.canApprovePayment && (
                            <Button variant="outline" className="text-destructive hover:text-destructive" onClick={() => setCancelOpen(true)}>
                                <Ban className="size-4" /> إلغاء الفاتورة
                            </Button>
                        )}
                        {invoice.canRecordPayment && (
                            <Button variant="outline" onClick={() => setPaymentMode('payment')}>
                                <Wallet className="size-4" /> تسجيل دفعة
                            </Button>
                        )}
                        {invoice.canDiscount && (
                            <Button variant="outline" onClick={() => setPaymentMode('discount')}>
                                <BadgePercent className="size-4" /> إضافة خصم
                            </Button>
                        )}
                        {invoice.canDeliver && (
                            <Button className="bg-green-600 text-white hover:bg-green-700" onClick={() => setDeliverOpen(true)}>
                                <PackageCheck className="size-4" /> تم تسليم العمل
                            </Button>
                        )}
                        {invoice.canRequestShipment && shipmentForm && (
                            <Button variant="outline" onClick={() => setShipmentOpen(true)}>
                                <Bike className="size-4" /> طلب توصيل
                            </Button>
                        )}
                        {invoice.canRefund && (
                            <Button variant="outline" onClick={() => setRefundOpen(true)}>
                                <Undo2 className="size-4" /> إنشاء مرتجع
                            </Button>
                        )}
                        {invoice.canEdit && (
                            <Button variant="outline" asChild>
                                <Link href={(invoice.type === 'product' ? posProduct : posService).edit(invoice.id).url}>
                                    <Pencil className="size-4" /> تعديل
                                </Link>
                            </Button>
                        )}
                        {invoice.canEditCustomer && (
                            <Button variant="outline" onClick={openCustomerDialog}>
                                <UserPen className="size-4" /> بيانات العميل
                            </Button>
                        )}
                        {invoice.canEditPaymentMethod && (
                            <Button variant="outline" onClick={() => openMethodDialog(null)}>
                                <CreditCard className="size-4" /> طريقة الدفع
                            </Button>
                        )}
                        {invoice.canReturn && (
                            <Button variant="outline" className="text-destructive hover:text-destructive" onClick={() => setReturnOpen(true)}>
                                <Undo2 className="size-4" /> استرجاع الفاتورة
                            </Button>
                        )}
                        {expenseForm && (
                            <Button variant="outline" onClick={() => setExpenseOpen(true)}>
                                <Coins className="size-4" /> تسجيل مصروف
                            </Button>
                        )}
                        {canPrint && invoice.status !== 'cancelled' && (
                            <>
                                {/* Task 93: the driver's note has its own button and is not printed
                                    automatically with the invoice. Task 170: a note per delivery
                                    that has a driver. */}
                                {invoice.shipments.map(
                                    (shipment, i) =>
                                        shipment.providerName && (
                                            <Button key={shipment.id} variant="outline" asChild>
                                                <a
                                                    href={serviceInvoice.deliveryNote({ invoice: invoice.id, shipment: shipment.id }).url}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                >
                                                    {/* The number matches "delivery N" in the details card — a driver may repeat. */}
                                                    <Bike className="size-4" /> بيان توصيل
                                                    {invoice.shipments.length > 1 && ` ${i + 1} — ${shipment.providerName}`}
                                                </a>
                                            </Button>
                                        ),
                                )}
                                {/* Task 190: after the delivery note and before the thermal receipt — like the delivery statement's button. */}
                                {settleForm &&
                                    invoice.shipments.map((shipment, i) => {
                                        if (!shipment.providerName) return null;
                                        const target = { ...shipment, invoiceNumber: invoice.invoiceNumber, shippingFee: shipment.fee };
                                        const suffix = invoice.shipments.length > 1 ? ` ${i + 1}` : '';
                                        return shipment.settlement ? (
                                            <Button
                                                key={`settle-${shipment.id}`}
                                                variant="outline"
                                                className="text-green-700"
                                                title={`${shipment.settlement.paidFromLabel} — ${shipment.settlement.settledByName ?? '—'} · اضغط لإلغاء التسوية`}
                                                onClick={() => setSettlement({ target, cancel: true })}
                                            >
                                                <HandCoins className="size-4" /> مسوّاة{suffix} — {formatCurrency(shipment.settlement.amount)}
                                            </Button>
                                        ) : (
                                            // Task 193: visible but disabled until the invoice is
                                            // settled; the tooltip is on the wrapper because a
                                            // disabled button is pointer-events-none.
                                            <span key={`settle-${shipment.id}`} title={invoice.paymentRemaining > 0 ? 'بانتظار سداد الفاتورة' : undefined}>
                                                <Button
                                                    variant="outline"
                                                    disabled={invoice.paymentRemaining > 0}
                                                    onClick={() => setSettlement({ target, cancel: false })}
                                                >
                                                    <HandCoins className="size-4" /> تسليم مبلغ التوصيل{suffix}
                                                </Button>
                                            </span>
                                        );
                                    })}
                                <Button variant="outline" asChild>
                                    <a href={`${printBase}?format=thermal`} target="_blank" rel="noreferrer">
                                        <ReceiptText className="size-4" /> إيصال حراري
                                    </a>
                                </Button>
                                <Button asChild>
                                    <a href={`${printBase}?format=a4`} target="_blank" rel="noreferrer">
                                        <Printer className="size-4" /> طباعة A4
                                    </a>
                                </Button>
                            </>
                        )}
                        {/* Task 185: the same two buttons as a "return requests" row. */}
                        {invoice.returnRequest?.canDecide && (
                            <>
                                <Button className="bg-emerald-600 text-white hover:bg-emerald-700" onClick={() => setReturnDecision('approve')}>
                                    <Check className="size-4" /> اعتماد طلب الاسترجاع
                                </Button>
                                <Button variant="outline" className="text-destructive hover:text-destructive" onClick={() => setReturnDecision('reject')}>
                                    <X className="size-4" /> رفض طلب الاسترجاع
                                </Button>
                            </>
                        )}
                    </div>
                </div>

                <PendingShipments invoice={invoice} />

                {/* Task 135: the reason the return request was rejected reaches the employee. */}
                {invoice.returnRequest?.status === 'rejected' && invoice.status !== 'returned' && (
                    <div
                        role="alert"
                        className="mb-6 flex items-start gap-3 rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-red-800 dark:border-red-900 dark:bg-red-950/30 dark:text-red-300"
                    >
                        <Undo2 className="mt-0.5 size-4 shrink-0" />
                        <div className="space-y-1">
                            <p className="text-sm font-semibold">رُفض طلب الاسترجاع</p>
                            <p className="text-sm whitespace-pre-line">{invoice.returnRequest.rejectionReason}</p>
                        </div>
                    </div>
                )}

                {/* Why the reviewer rejected the invoice — shown to everyone who may view it, the
                    employee who raised it above all (Task 18). Task 225: the same bar carries the
                    return reason. */}
                {(returned || invoice.status === 'cancelled') && statusReason && (
                    <div
                        role="alert"
                        className="mb-6 flex items-start gap-3 rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-red-800 dark:border-red-900 dark:bg-red-950/30 dark:text-red-300"
                    >
                        {returned ? <Undo2 className="mt-0.5 size-4 shrink-0" /> : <Ban className="mt-0.5 size-4 shrink-0" />}
                        <div className="space-y-1">
                            <p className="text-sm font-semibold">{returned ? 'سبب الاسترجاع' : 'أُلغيت هذه الفاتورة'}</p>
                            <p className="text-sm whitespace-pre-line">{statusReason}</p>
                            {!returned && (invoice.cancelledByName || invoice.cancelledAt) && (
                                <p className="text-xs opacity-80">
                                    {invoice.cancelledByName && <>بواسطة {invoice.cancelledByName}</>}
                                    {invoice.cancelledByName && invoice.cancelledAt && ' — '}
                                    {invoice.cancelledAt && formatDateTime(invoice.cancelledAt)}
                                </p>
                            )}
                        </div>
                    </div>
                )}

                {/* The payments: the deposit and those after it, and what the customer still owes.
                    Shown whenever there is a payment or the invoice still accepts collection. */}
                {(hasPayments || invoice.canRecordPayment) && (
                    <Card className="mb-6">
                        <CardHeader className="pb-3">
                            <CardTitle className="flex flex-wrap items-center justify-between gap-2 text-base">
                                <span className="flex items-center gap-2">
                                    <Wallet className="size-4" /> الدفعات
                                </span>
                                <span className="flex flex-wrap items-center gap-x-6 gap-y-1 text-sm font-normal">
                                    <span className="text-muted-foreground">
                                        المحصَّل:{' '}
                                        <span className="font-semibold text-green-700 tabular-nums dark:text-green-400" dir="ltr">
                                            {formatCurrency(invoice.paidAmount)}
                                        </span>
                                    </span>
                                    <span className="text-muted-foreground">
                                        المتبقي:{' '}
                                        <span
                                            className={`font-semibold tabular-nums ${invoice.paymentRemaining > 0 ? 'text-amber-700 dark:text-amber-400' : ''}`}
                                            dir="ltr"
                                        >
                                            {formatCurrency(invoice.paymentRemaining)}
                                        </span>
                                    </span>
                                </span>
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            {hasPayments ? (
                                <div className="divide-y">
                                    {invoice.payments!.map((payment, i) => (
                                        <div key={payment.id} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                                            <div className="flex flex-wrap items-center gap-3">
                                                <Badge variant="outline">{i === 0 ? 'عربون' : `دفعة ${i + 1}`}</Badge>
                                                <span className="text-muted-foreground tabular-nums" dir="ltr">
                                                    {payment.paidAt ? formatDateTime(payment.paidAt) : '—'}
                                                </span>
                                                {/* Old payments may carry no payment method — they
                                                    are shown as "unspecified" and not forced to be
                                                    corrected, since the table is insert-only. */}
                                                <span className={payment.paymentMethod ? 'text-muted-foreground' : 'text-muted-foreground/70 italic'}>
                                                    {payment.paymentMethod ?? 'غير محدّدة'}
                                                </span>
                                                {/* Task 99: the method alone is corrected — not the amount or date. */}
                                                {invoice.canEditPaymentRows && (
                                                    <Button
                                                        variant="ghost"
                                                        size="icon"
                                                        className="size-7"
                                                        title="تغيير طريقة هذه الدفعة"
                                                        onClick={() => openMethodDialog(payment)}
                                                    >
                                                        <Pencil className="size-3.5" />
                                                        <span className="sr-only">تغيير طريقة هذه الدفعة</span>
                                                    </Button>
                                                )}
                                                <ReceiptLinks receipts={payment.receipts} />
                                                {payment.notes && <span className="text-muted-foreground text-xs">{payment.notes}</span>}
                                            </div>
                                            <div className="flex items-center gap-3">
                                                <span className="font-semibold tabular-nums" dir="ltr">
                                                    {formatCurrency(payment.amount)}
                                                </span>
                                                <span className="text-muted-foreground text-xs">{payment.recordedByName ?? '—'}</span>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            ) : (
                                <p className="text-muted-foreground py-2 text-sm">لم تُسجَّل أي دفعة على هذه الفاتورة بعد.</p>
                            )}
                            {invoice.canRecordPayment && (
                                <Button variant="outline" size="sm" className="mt-3" onClick={() => setPaymentMode('payment')}>
                                    <Wallet className="size-4" /> تسجيل دفعة
                                </Button>
                            )}
                        </CardContent>
                    </Card>
                )}

                {invoice.refunds && invoice.refunds.length > 0 && (
                    <Card className="mb-6 border-amber-200 bg-amber-50/40">
                        <CardHeader className="pb-3">
                            <CardTitle className="flex flex-wrap items-center justify-between gap-2 text-base">
                                <span className="flex items-center gap-2 text-amber-800">
                                    <Undo2 className="size-4" /> المرتجعات
                                </span>
                                <span className="flex flex-wrap items-center gap-x-6 gap-y-1 text-sm font-normal">
                                    <span className="text-muted-foreground">
                                        إجمالي المرتجع:{' '}
                                        <span className="text-destructive font-semibold tabular-nums" dir="ltr">
                                            −{formatCurrency(invoice.refundedTotal)}
                                        </span>
                                    </span>
                                    <span className="text-muted-foreground">
                                        المتبقي القابل للإرجاع:{' '}
                                        <span className="font-semibold tabular-nums" dir="ltr">
                                            {formatCurrency(invoice.refundableRemaining)}
                                        </span>
                                    </span>
                                </span>
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <div className="divide-y divide-amber-100">
                                {invoice.refunds.map((refund) => (
                                    <div key={refund.id} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                                        <div className="flex flex-wrap items-center gap-3">
                                            <span className="text-muted-foreground tabular-nums" dir="ltr">
                                                {refund.createdAt ? formatDateTime(refund.createdAt) : '—'}
                                            </span>
                                            <span>{refund.reason}</span>
                                            {refund.stockReversed && (
                                                <Badge variant="outline" className="border-green-200 bg-green-50 text-green-700">
                                                    أُرجع المخزون
                                                </Badge>
                                            )}
                                        </div>
                                        <div className="flex items-center gap-3">
                                            <span className="text-destructive font-semibold tabular-nums" dir="ltr">
                                                −{formatCurrency(refund.amount)}
                                            </span>
                                            <span className="text-muted-foreground">{refund.paymentMethodName ?? '—'}</span>
                                            <span className="text-muted-foreground">{refund.userName ?? '—'}</span>
                                            {canPrint && (
                                                <>
                                                    {refundPrintLink(refund.id, 'thermal', <ReceiptText className="size-4" />)}
                                                    {refundPrintLink(refund.id, 'a4', <Printer className="size-4" />)}
                                                </>
                                            )}
                                            {refund.canRevise && (
                                                <>
                                                    <Button
                                                        variant="ghost"
                                                        size="icon"
                                                        className="size-7"
                                                        title="تعديل المرتجع"
                                                        onClick={() => setRefundRevision({ refund, mode: 'edit' })}
                                                    >
                                                        <Pencil className="size-4" />
                                                    </Button>
                                                    <Button
                                                        variant="ghost"
                                                        size="icon"
                                                        className="text-destructive size-7"
                                                        title="التراجع عن المرتجع"
                                                        onClick={() => setRefundRevision({ refund, mode: 'undo' })}
                                                    >
                                                        <Undo2 className="size-4" />
                                                    </Button>
                                                </>
                                            )}
                                        </div>
                                        {refund.receipts.length > 0 && (
                                            <div className="w-full">
                                                <ReceiptLinks receipts={refund.receipts} />
                                            </div>
                                        )}
                                        {refund.revisions.map((revision, n) => (
                                            <p key={n} className="text-muted-foreground w-full text-xs">
                                                سبب التعديل: <span className="text-foreground">{revision.reason ?? '—'}</span> —{' '}
                                                {revision.userName ?? '—'}
                                                {revision.createdAt && `، ${formatDateTime(revision.createdAt)}`}
                                            </p>
                                        ))}
                                    </div>
                                ))}
                            </div>
                        </CardContent>
                    </Card>
                )}

                <div className="grid gap-6 lg:grid-cols-3">
                    {/* Line items */}
                    <Card className="lg:col-span-2">
                        <CardHeader>
                            <CardTitle>بنود الفاتورة</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <DataTable
                                className="rounded-none border-0 bg-transparent shadow-none"
                                columns={lineColumns}
                                data={invoice.lines}
                                keyExtractor={(line) => invoice.lines.indexOf(line)}
                            />

                            <InvoiceNotes notes={invoice.notes} />
                            <InternalNotesCard
                                type={invoice.type}
                                id={invoice.id}
                                notes={invoice.internalNotes}
                                canEdit={invoice.canEditInternalNotes}
                            />

                            <Separator className="my-4" />

                            <div className="ms-auto max-w-xs space-y-2">
                                <TotalRow label="المجموع الفرعي" value={formatCurrency(totals.subtotal)} />
                                {totals.discounts[0] > 0 && <TotalRow label="خصم المستوى" value={`−${formatCurrency(totals.discounts[0])}`} />}
                                {totals.discounts[1] > 0 && <TotalRow label="خصم الكوبون" value={`−${formatCurrency(totals.discounts[1])}`} />}
                                {totals.discounts[2] > 0 && <TotalRow label="خصم المندوب" value={`−${formatCurrency(totals.discounts[2])}`} />}
                                {totals.discounts[3] > 0 && <TotalRow label="خصم النقاط" value={`−${formatCurrency(totals.discounts[3])}`} />}
                                {totals.discounts[4] > 0 && <TotalRow label="خصم إضافي" value={`−${formatCurrency(totals.discounts[4])}`} />}
                                {/* Task 93: delivery is a clear separate line above the total — an
                                    addition, not a discount, and shown even when free. */}
                                {invoice.shippingFee !== null && invoice.shippingFee !== undefined && (
                                    <TotalRow
                                        label={invoice.shippingProviderName ? `التوصيل — ${invoice.shippingProviderName}` : 'التوصيل'}
                                        value={invoice.shippingFee > 0 ? formatCurrency(totals.shipping) : 'مجاني'}
                                    />
                                )}
                                <TotalRow label={`الضريبة (${invoice.vatPct}%)`} value={formatCurrency(totals.vatAmount)} />
                                <Separator className="my-1" />
                                <TotalRow label="الإجمالي" value={formatCurrency(totals.total)} strong />
                                {invoice.agents
                                    .filter((a) => a.rebate > 0)
                                    .map((a, i) => (
                                        <TotalRow
                                            key={i}
                                            label={`عمولة المندوب المرتجعة${a.name ? ` (${a.name})` : ''}`}
                                            value={formatCurrency(a.rebate)}
                                        />
                                    ))}
                                {invoice.agents
                                    .filter((a) => a.lineCommission > 0)
                                    .map((a, i) => (
                                        <TotalRow
                                            key={`lc-${i}`}
                                            label={`عمولة البنود${a.name ? ` (${a.name})` : ''}`}
                                            value={formatCurrency(a.lineCommission)}
                                        />
                                    ))}
                            </div>
                        </CardContent>
                    </Card>

                    {/* Meta */}
                    <Card>
                        <CardHeader>
                            <CardTitle>التفاصيل</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <MetaRow label="العميل" value={invoice.customerName ?? 'عميل نقدي'} />
                            {invoice.customerPhone && <MetaRow label="الهاتف" value={<span dir="ltr">{invoice.customerPhone}</span>} />}
                            {invoice.customerTaxNumber && (
                                <MetaRow label="الرقم الضريبي للعميل" value={<span dir="ltr">{invoice.customerTaxNumber}</span>} />
                            )}
                            <MetaRow label="طريقة الدفع" value={invoice.paymentMethod ?? '—'} />
                            {/* Task 99: a change after approval rewrites a past day's cash, so its
                                trace is visible here and not in the log alone. */}
                            {paymentMethodHistory.length > 0 && (
                                <ul className="text-muted-foreground mb-1 space-y-0.5 text-xs">
                                    {paymentMethodHistory.map((change) => (
                                        <li key={change.id}>
                                            {change.isPayment ? 'دفعة: ' : ''}عُدّلت من {change.old ?? 'غير محدّدة'} إلى {change.new ?? '—'}
                                            {change.byName && <> — {change.byName}</>}
                                            {change.at && <> — {formatDateTime(change.at)}</>}
                                        </li>
                                    ))}
                                </ul>
                            )}
                            {(invoice.deliveryAt || invoice.deliveredAt) && (
                                <MetaRow
                                    label="موعد التسليم"
                                    value={
                                        <DeliveryBadge
                                            deliveryAt={invoice.deliveryAt}
                                            deliveryStatus={invoice.deliveryStatus}
                                            deliveredAt={invoice.deliveredAt}
                                        />
                                    }
                                />
                            )}
                            {invoice.deliveredAt && (
                                <MetaRow
                                    label="سُلّم في"
                                    value={
                                        <span>
                                            {formatDateTime(invoice.deliveredAt)}
                                            {invoice.deliveredByName && (
                                                <span className="text-muted-foreground"> — بواسطة {invoice.deliveredByName}</span>
                                            )}
                                        </span>
                                    }
                                />
                            )}
                            {/* A bare tag, not Link: the destination is a file streamed from the
                                private disk, not an Inertia page, and Link intercepts the click and
                                requests it as an Inertia request (ignoring target), so nothing opens
                                — like the payment receipt link in the payments table above. */}
                            {invoice.receipts.length > 0 && <MetaRow label="إيصال التحويل" value={<ReceiptLinks receipts={invoice.receipts} />} />}
                            {/* Task 109: the delivery data — one delivery per block (Task 170). */}
                            {invoice.shipments.map((shipment, i) => (
                                <div key={shipment.id}>
                                    <Separator className="my-3" />
                                    <p className="mb-1 text-sm font-semibold">
                                        التوصيل{invoice.shipments.length > 1 && ` ${i + 1}`}
                                    </p>
                                    {shipment.providerName && (
                                        <MetaRow
                                            label="السائق"
                                            value={
                                                <span>
                                                    {shipment.providerName}
                                                    {shipment.providerPhone && (
                                                        <>
                                                            {' — '}
                                                            <a href={`tel:${shipment.providerPhone}`} dir="ltr" className="text-primary hover:underline">
                                                                {shipment.providerPhone}
                                                            </a>
                                                        </>
                                                    )}
                                                </span>
                                            }
                                        />
                                    )}
                                    {shipment.zoneName && <MetaRow label="المنطقة" value={shipment.zoneName} />}
                                    {shipment.distanceKm !== null && <MetaRow label="المسافة" value={`${shipment.distanceKm} كم`} />}
                                    {shipment.address && <MetaRow label="العنوان" value={<span className="whitespace-pre-line">{shipment.address}</span>} />}
                                    {invoice.shipments.length > 1 && (
                                        <MetaRow label="القيمة" value={shipment.fee > 0 ? <span dir="ltr">{formatCurrency(shipment.fee)}</span> : 'مجاني'} />
                                    )}
                                </div>
                            ))}
                            {invoice.shipments.length > 0 && <Separator className="my-3" />}
                            {invoice.paidAt && <MetaRow label="تاريخ الدفع" value={formatDateTime(invoice.paidAt)} />}
                            <MetaRow label="الموظف" value={invoice.userName ?? '—'} />
                            {invoice.employeeCommission !== null && (
                                <MetaRow label="عمولة الموظف" value={<span dir="ltr">{formatCurrency(invoice.employeeCommission)}</span>} />
                            )}
                            {invoice.helpers.map((helper, i) => (
                                <div key={i}>
                                    <MetaRow
                                        label={`مساعد — ${helper.serviceName}`}
                                        value={
                                            <span>
                                                {helper.name ?? '—'}
                                                {helper.commission !== null && (
                                                    <>
                                                        {' '}
                                                        · <span dir="ltr">{formatCurrency(helper.commission)}</span>
                                                    </>
                                                )}
                                            </span>
                                        }
                                    />
                                    {/* Task 200: where their commission came from — their share (a percentage or a fixed amount) and their commission rate on it. */}
                                    <p className="text-muted-foreground pb-1 text-xs">
                                        الحصّة:{' '}
                                        {helper.shareType === 'percentage' ? (
                                            <span dir="ltr">{helper.shareValue}%</span>
                                        ) : (
                                            <>
                                                مبلغ ثابت <span dir="ltr">{formatCurrency(helper.shareValue)}</span>
                                            </>
                                        )}{' '}
                                        (صافي <span dir="ltr">{formatCurrency(helper.shareNet)}</span>)
                                        {helper.commissionPct !== null && (
                                            <>
                                                {' '}
                                                · العمولة <span dir="ltr">{helper.commissionPct}%</span>
                                            </>
                                        )}
                                    </p>
                                </div>
                            ))}
                            <Separator className="my-3" />
                            <MetaRow label="الفرع" value={invoice.branch.name ?? '—'} />
                            {invoice.branch.taxNumber && <MetaRow label="الرقم الضريبي" value={<span dir="ltr">{invoice.branch.taxNumber}</span>} />}
                        </CardContent>
                    </Card>
                </div>

                {/* Task 112: the expenses linked to the order — for whoever manages expenses, and for the employee owning the invoice, read-only (Task 254). */}
                {invoice.linkedExpenses.length > 0 && (
                    <Card className="mt-6">
                        <CardHeader>
                            <CardTitle className="flex items-center justify-between gap-2 text-base">
                                <span>مصروفات مرتبطة</span>
                                <span className="text-amber-600" dir="ltr">
                                    {/* Task 157: a request not accepted is outside the total. */}
                                    {/* Task 187: this invoice's share of each expense. */}
                                    {formatCurrency(invoice.linkedExpenses.reduce((sum, e) => sum + (e.pendingRequest ? 0 : e.amount), 0))}
                                </span>
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="divide-y">
                            {invoice.linkedExpenses.map((expense) => (
                                <div key={expense.id} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                                    <span className="flex items-center gap-2 font-medium">
                                        {expense.categoryName ?? '—'}
                                        {expense.pendingRequest && (
                                            <Badge variant="outline" className="text-amber-600">
                                                بانتظار المحاسب
                                            </Badge>
                                        )}
                                    </span>
                                    <span className="text-muted-foreground">
                                        {expense.date} — {expense.paidFromLabel}
                                    </span>
                                    <span className="flex flex-wrap items-center gap-3">
                                        {expense.attachments.map((file, n) => (
                                            <a
                                                key={file.id}
                                                href={file.url}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                title={file.name}
                                                className="text-primary inline-flex items-center gap-1 hover:underline"
                                            >
                                                <Paperclip className="size-3.5" /> المرفق{expense.attachments.length > 1 ? ` ${n + 1}` : ''}
                                            </a>
                                        ))}
                                        <span className="font-semibold" dir="ltr">
                                            {formatCurrency(expense.amount)}
                                        </span>
                                        {expense.amount !== expense.total && (
                                            <span className="text-muted-foreground text-xs">من {formatCurrency(expense.total)}</span>
                                        )}
                                        {expense.canApprove && (
                                            <Button variant="outline" size="sm" onClick={() => router.post(approveExpense.url(expense.id), {}, { preserveScroll: true })}>
                                                <CheckCircle2 className="size-3.5" /> اعتماد
                                            </Button>
                                        )}
                                        {expense.canUnapprove && (
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                title="إلغاء الاعتماد"
                                                aria-label="إلغاء الاعتماد"
                                                onClick={() => router.post(unapproveExpense.url(expense.id), {}, { preserveScroll: true })}
                                            >
                                                <Undo2 className="size-3.5" />
                                            </Button>
                                        )}
                                    </span>
                                </div>
                            ))}
                        </CardContent>
                    </Card>
                )}

                {/* Task 100: the internal thread — deferred, so the page does not wait for it. Task
                    130: the `thread ?` condition is not redundant on top of `<Deferred>`. A visit
                    with preserveState (which is the **default** of router.patch/post/delete —
                    approving, delivering and editing the customer are all so) re-renders the page
                    without remounting it, so `<Deferred>` keeps its "arrived" state while the
                    server's full response does not carry the deferred prop — and the child is
                    rendered with the prop undefined. It comes back right afterwards, because every
                    setting of the page requests the deferred ones again. */}
                {hasThread && (
                    <Deferred data="thread" fallback={THREAD_SKELETON}>
                        {thread ? <InvoiceThread invoiceId={invoice.id} thread={thread} /> : THREAD_SKELETON}
                    </Deferred>
                )}
            </div>

            {shipmentForm && <ShipmentRequestDialog open={shipmentOpen} onOpenChange={setShipmentOpen} invoiceId={invoice.id} form={shipmentForm} />}

            {(invoice.canRecordPayment || invoice.canDiscount) && (
                <RecordPaymentModal
                    mode={paymentMode ?? 'payment'}
                    open={paymentMode !== null}
                    onOpenChange={(open) => !open && setPaymentMode(null)}
                    invoiceType={invoice.type}
                    invoiceId={invoice.id}
                    invoiceNumber={invoice.invoiceNumber}
                    remaining={invoice.paymentRemaining}
                    discountBase={invoice.discountBase}
                    minPayment={invoice.minPayment}
                    paymentMethods={paymentMethodOptions}
                />
            )}

            {expenseForm && (
                <ExpenseFormModal
                    open={expenseOpen}
                    onOpenChange={setExpenseOpen}
                    categories={expenseForm.categories}
                    bankAccounts={expenseForm.bankAccounts}
                    branches={expenseForm.branches}
                    isRequest={expenseForm.isRequest}
                    // Task 149: the unit price = the invoice's materials cost (empty if none), and
                    // the invoice is linked.
                    defaults={{
                        unit_price: materialsTotal > 0 ? materialsTotal.toFixed(2) : '',
                        invoice: { id: String(invoice.id), label: invoice.invoiceNumber, amount: '' },
                    }}
                />
            )}

            {settlement && settleForm &&
                (settlement.cancel ? (
                    <CancelSettlementDialog row={settlement.target} onClose={() => setSettlement(null)} />
                ) : (
                    <SettleDeliveryDialog row={settlement.target} categories={settleForm.categories} bankAccounts={settleForm.bankAccounts} onClose={() => setSettlement(null)} />
                ))}

            {invoice.returnRequest?.canDecide && (
                <ReturnRequestDialogs
                    approving={returnDecision === 'approve' ? invoice.returnRequest : null}
                    rejecting={returnDecision === 'reject' ? invoice.returnRequest : null}
                    paymentMethods={paymentMethodOptions}
                    onClose={() => setReturnDecision(null)}
                />
            )}

            <RefundReviseDialog
                key={refundRevision ? `${refundRevision.mode}-${refundRevision.refund.id}` : 'closed'}
                revision={refundRevision}
                maxAmount={Math.round(((refundRevision?.refund.amount ?? 0) + invoice.refundableRemaining) * 100) / 100}
                paymentMethods={paymentMethodOptions}
                onClose={() => setRefundRevision(null)}
            />

            {invoice.canRefund && (
                <RefundFormModal
                    key={refundOpen ? 'open' : 'closed'}
                    open={refundOpen}
                    onOpenChange={setRefundOpen}
                    presetNumber={invoice.invoiceNumber}
                />
            )}

            {/* The customer's data — a correction of the linked record, or registering a customer for a cash invoice */}
            <Dialog open={customerOpen} onOpenChange={(open) => !open && !savingCustomer && setCustomerOpen(false)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>بيانات عميل الفاتورة {invoice.invoiceNumber}</DialogTitle>
                        <DialogDescription>
                            {invoice.customerName
                                ? 'تُحدَّث بيانات العميل في سجلّه، فتظهر أينما ورد لا في هذه الفاتورة وحدها.'
                                : 'يُسجَّل عميل لهذه الفاتورة برقم جواله — وإن كان الرقم لعميل مسجَّل رُبط بها.'}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-3">
                        <div className="space-y-1.5">
                            <Label htmlFor="customer-name">اسم العميل</Label>
                            <Input
                                id="customer-name"
                                value={customerForm.full_name}
                                onChange={(e) => setCustomerForm((f) => ({ ...f, full_name: e.target.value }))}
                            />
                            {customerErrors.full_name && <p className="text-destructive text-xs">{customerErrors.full_name}</p>}
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="customer-phone">رقم الجوال</Label>
                            <Input
                                id="customer-phone"
                                dir="ltr"
                                value={customerForm.phone}
                                onChange={(e) => setCustomerForm((f) => ({ ...f, phone: e.target.value }))}
                            />
                            {customerErrors.phone && <p className="text-destructive text-xs">{customerErrors.phone}</p>}
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="customer-tax">الرقم الضريبي (اختياري)</Label>
                            <Input
                                id="customer-tax"
                                dir="ltr"
                                inputMode="numeric"
                                maxLength={15}
                                value={customerForm.tax_number}
                                onChange={(e) => setCustomerForm((f) => ({ ...f, tax_number: e.target.value }))}
                            />
                            {customerErrors.tax_number && <p className="text-destructive text-xs">{customerErrors.tax_number}</p>}
                        </div>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setCustomerOpen(false)} disabled={savingCustomer}>
                            تراجع
                        </Button>
                        <Button onClick={saveCustomer} disabled={savingCustomer}>
                            <UserPen className="size-4" /> حفظ البيانات
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* The payment method — no invoice is approved without one, and this is the accountant's
                door to it. After approval it is a correction of the cashier's mistake (Task 99), for
                the invoice or for one of its payments. */}
            <Dialog open={methodOpen} onOpenChange={(open) => !open && !savingMethod && setMethodOpen(false)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {methodPayment
                                ? `طريقة دفعة ${formatCurrency(methodPayment.amount)} على الفاتورة ${invoice.invoiceNumber}`
                                : `طريقة دفع الفاتورة ${invoice.invoiceNumber}`}
                        </DialogTitle>
                        <DialogDescription>
                            {methodPayment
                                ? 'تتغيّر الطريقة وحدها — المبلغ والتاريخ يبقيان كما سُجّلا، ويُحفظ التغيير في سجلّ الفاتورة.'
                                : invoice.status === 'due'
                                  ? 'كيف حُصِّل مبلغ هذه الفاتورة. لا تُعتمد الفاتورة قبل تحديدها.'
                                  : 'تصحيح طريقة دفع فاتورة معتمدة — ينقل مبلغها في تقرير المبيعات إلى الطريقة الجديدة، ويُحفظ التغيير في سجلّ الفاتورة.'}
                        </DialogDescription>
                    </DialogHeader>
                    {paymentMethodOptions.length === 0 ? (
                        <p className="text-destructive text-sm">لا توجد طرق دفع مفعّلة لهذا الفرع — أضفها من الإعدادات أولاً.</p>
                    ) : (
                        <div className="space-y-3">
                            <Select value={methodId ? String(methodId) : undefined} onValueChange={(v) => setMethodId(Number(v))}>
                                <SelectTrigger>
                                    <SelectValue placeholder="اختر طريقة الدفع" />
                                </SelectTrigger>
                                <SelectContent>
                                    {paymentMethodOptions.map((m) => (
                                        <SelectItem key={m.id} value={String(m.id)}>
                                            {m.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            {methodErrors.payment_method_id && <p className="text-destructive text-xs">{methodErrors.payment_method_id}</p>}
                            {methodNeedsReceipt && (
                                <ReceiptField
                                    id="method-receipt"
                                    onChange={setMethodReceipts}
                                    error={receiptError(methodErrors)}
                                    disabled={savingMethod}
                                    existing={methodExistingReceipts}
                                />
                            )}
                        </div>
                    )}
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setMethodOpen(false)} disabled={savingMethod}>
                            تراجع
                        </Button>
                        <Button
                            onClick={savePaymentMethod}
                            disabled={
                                savingMethod || !methodId || methodReceiptMissing || (methodId === methodCurrentId && methodReceipts.length === 0)
                            }
                            title={methodReceiptMissing ? 'أرفق إيصال التحويل أولاً' : undefined}
                        >
                            <CreditCard className="size-4" /> حفظ طريقة الدفع
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Approve-payment confirmation */}
            <Dialog open={approveOpen} onOpenChange={(open) => !open && setApproveOpen(false)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>اعتماد دفع الفاتورة</DialogTitle>
                        <DialogDescription>
                            سيتم تحويل الفاتورة {invoice.invoiceNumber} إلى مدفوعة بمبلغ {formatCurrency(invoice.totalAmount)} واحتساب نقاط الولاء إن
                            وُجدت.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setApproveOpen(false)} disabled={approving}>
                            تراجع
                        </Button>
                        <Button onClick={() => confirmApprove()} disabled={approving}>
                            <CheckCircle2 className="size-4" /> تأكيد الدفع
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <MaterialsShortageDialog
                message={materialsShortage}
                processing={approving}
                onCancel={() => setMaterialsShortage(null)}
                onConfirm={() => confirmApprove(true)}
            />

            {/* Delivery confirmation (Task 31) */}
            <Dialog open={deliverOpen} onOpenChange={(open) => !open && !delivering && setDeliverOpen(false)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>تم تسليم العمل</DialogTitle>
                        <DialogDescription>
                            تُختم الفاتورة {invoice.invoiceNumber} بأن عملها سُلّم للعميل الآن، فتصير حالة موعد التسليم «تم تسليم العمل». لا يتغيّر
                            شيء في مبلغ الفاتورة ولا في حالتها المالية.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeliverOpen(false)} disabled={delivering}>
                            تراجع
                        </Button>
                        <Button className="bg-green-600 text-white hover:bg-green-700" onClick={confirmDeliver} disabled={delivering}>
                            <PackageCheck className="size-4" /> تأكيد التسليم
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Return confirmation */}
            <Dialog open={returnOpen} onOpenChange={(open) => !open && !returning && setReturnOpen(false)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{invoice.refundableRemaining > 0 ? 'طلب استرجاع الفاتورة' : 'استرجاع الفاتورة'}</DialogTitle>
                        <DialogDescription>
                            {invoice.refundableRemaining > 0 ? (
                                <>
                                    حُصِّل من الفاتورة {formatCurrency(invoice.refundableRemaining)}، فيُرفع طلب استرجاع يعتمده المحاسب أو
                                    الإدارة ويحدّد طريقة ردّ المبلغ للعميل. لا تتغيّر الفاتورة حتى يُعتمد الطلب.
                                </>
                            ) : (
                                <>
                                    تبقى الفاتورة {invoice.invoiceNumber} ظاهرة في القوائم بحالة «مرتجع» ولا تُحذف، مع عكس العمولة
                                    غير المدفوعة واسترجاع أي نقاط مستبدلة. لا يمكن التراجع عن هذا الإجراء.
                                </>
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-1">
                        <label htmlFor="invoice-return-reason" className="text-sm font-medium">
                            سبب الاسترجاع <span className="text-muted-foreground font-normal">(اختياري)</span>
                        </label>
                        <textarea
                            id="invoice-return-reason"
                            rows={3}
                            value={returnReason}
                            onChange={(e) => setReturnReason(e.target.value)}
                            placeholder="سبب استرجاع الفاتورة..."
                            disabled={returning}
                            className="border-input bg-background ring-offset-background placeholder:text-muted-foreground focus-visible:ring-ring flex min-h-[80px] w-full rounded-md border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50"
                        />
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setReturnOpen(false)} disabled={returning}>
                            تراجع
                        </Button>
                        <Button
                            variant="destructive"
                            onClick={confirmReturn}
                            disabled={returning}
                        >
                            <Undo2 className="size-4" /> {invoice.refundableRemaining > 0 ? 'رفع الطلب' : 'تأكيد الاسترجاع'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Cancel a due invoice */}
            <Dialog open={cancelOpen} onOpenChange={(open) => !open && !cancelling && setCancelOpen(false)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>إلغاء الفاتورة {invoice.invoiceNumber}</DialogTitle>
                        <DialogDescription>تبقى الفاتورة ظاهرة بحالة «ملغاة» ويُبلَّغ صاحبها بالسبب.</DialogDescription>
                    </DialogHeader>
                    <div className="space-y-1">
                        <label htmlFor="invoice-cancel-reason" className="text-sm font-medium">
                            سبب الإلغاء
                        </label>
                        <textarea
                            id="invoice-cancel-reason"
                            rows={3}
                            value={cancelReason}
                            onChange={(e) => {
                                setCancelReason(e.target.value);
                                setCancelError(null);
                            }}
                            disabled={cancelling}
                            className="border-input bg-background ring-offset-background placeholder:text-muted-foreground focus-visible:ring-ring flex min-h-[80px] w-full rounded-md border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50"
                        />
                        {cancelError && <p className="text-destructive text-sm">{cancelError}</p>}
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setCancelOpen(false)} disabled={cancelling}>
                            تراجع
                        </Button>
                        <Button variant="destructive" onClick={confirmCancel} disabled={cancelling}>
                            <Ban className="size-4" /> تأكيد الإلغاء
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
