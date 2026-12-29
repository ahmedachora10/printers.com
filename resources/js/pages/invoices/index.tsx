import { DataTable, TablePagination, type ColumnDef } from '@/components/data-table';
import DeliveryBadge from '@/components/invoices/delivery-badge';
import InvoiceCustomerFields, { type InvoiceCustomerErrors, type InvoiceCustomerFormData } from '@/components/invoices/invoice-customer-fields';
import { ActiveFilterChips, type FilterChip } from '@/components/reports/active-filter-chips';
import DateRangeBar from '@/components/reports/date-range-bar';
import FilterSearch from '@/components/reports/filter-search';
import { FilterField, FilterMultiSelect, FilterSelect } from '@/components/reports/filter-fields';
import { FilterModal } from '@/components/reports/filter-modal';
import { Input } from '@/components/ui/input';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { TableCell, TableRow } from '@/components/ui/table';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/components/ui/tooltip';
import { useReportFilters, type FilterValues } from '@/hooks/use-report-filters';
import AppLayout from '@/layouts/app-layout';
import { INVOICE_STATUS_COLORS } from '@/lib/invoice';
import { cn, formatCurrency, formatDateNumeric } from '@/lib/utils';
import serviceInvoice from '@/routes/invoices/service';
import posProduct from '@/routes/pos/product';
import posService from '@/routes/pos/service';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { type InvoiceFilters, type InvoiceListItem, type PaginatedInvoice } from '@/types/invoice';
import { Link, router, usePage } from '@inertiajs/react';
import { CheckCircle2, Eye, Info, Loader2, MessageSquare, MoreHorizontal, PackageCheck, Pencil, Printer, Undo2, UserPlus } from 'lucide-react';
import { useMemo, useState } from 'react';
import { toast } from 'sonner';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'الفواتير', href: '/invoices' }];

const INVOICES_URL = '/invoices';
/**
 * What changes with filtering and pagination — the option lists do not change, so they are not
 * reloaded.
 */
const FILTERED_PROPS = ['items', 'filters', 'totals'];

/** Row actions are thumb-sized on touch and shrink back to the table scale at md. */
const ACTION_BUTTON = 'size-11 p-0 md:size-8';

const TYPE_COLORS: Record<string, string> = {
    product: 'border-blue-200 bg-blue-50 text-blue-700',
    service: 'border-purple-200 bg-purple-50 text-purple-700',
    // A service invoice whose lines are all products, or some of them (Task 314).
    all: 'border-blue-200 bg-blue-50 text-blue-700',
    some: 'border-teal-200 bg-teal-50 text-teal-700',
};

// The delivery date concerns service invoices, so choosing either option excludes product invoices
// from the result.
const DELIVERY_OPTIONS = [
    { value: 'today', label: 'تسليم اليوم' },
    { value: 'overdue', label: 'متأخر عن موعده' },
    { value: 'delivered', label: 'تم التسليم' },
];

/** Modal-only filters — the search box and the date range apply on their own. */
const MODAL_KEYS = ['type', 'branch_id', 'status', 'delivery', 'user_id', 'payment_method_id', 'branch_service_id', 'messages', 'time_from', 'time_to'];

/** Task 207 — picking out the invoices that have internal notes. */
const MESSAGES_OPTIONS = [{ value: 'any', label: 'عليها ملاحظات' }];

interface NamedOption {
    id: number;
    name: string;
    /** null = no branch (the super admin). */
    branchId?: number | null;
    /** Task 242 — payment methods: their branches, and empty = general for every branch. */
    branchIds?: number[];
}

interface Props {
    items: PaginatedInvoice;
    isSuperAdmin: boolean;
    availableTypes: { value: string; label: string }[];
    branches: { id: number; name: string }[] | null;
    /** The status options come from the server — no manual copy to fall behind InvoiceStatusEnum */
    statusOptions: { value: string; label: string }[];
    filterOptions: { employees: NamedOption[]; paymentMethods: NamedOption[]; services: (NamedOption & { serviceName: string })[] };
    filters: InvoiceFilters;
    /** Task 169: the total of everything matching the filters, not of the visible page alone. */
    /** Task 173: materials is for reviewers alone, and its presence shows the materials cost column. */
    totals: { total: number; remaining: number; materials?: number; commission?: number };
}

export default function InvoicesIndex({ items, isSuperAdmin, availableTypes, branches, statusOptions, filterOptions, filters, totals }: Props) {
    // Task 125: the auditor views and does not print.
    const canPrint = usePage<SharedData>().props.auth.role !== 'auditor';
    const showsMaterials = totals.materials !== undefined;
    // Task 293: like materials — its presence in the totals shows the column.
    const showsCommission = totals.commission !== undefined;
    // Filtering follows the report pages: the selects live in a modal, the date
    // range stays visible above the table, and applied values show as removable
    // chips. 'all' is the cleared value for the single selects and '' for the
    // multi-selects (a comma-separated id list) — useReportFilters drops both
    // from the query, so the controller keeps seeing an absent parameter.
    const defaults = useMemo<FilterValues>(
        () => ({
            search: '',
            type: 'all',
            status: '',
            branch_id: '',
            delivery: '',
            user_id: '',
            payment_method_id: '',
            branch_service_id: '',
            date_from: '',
            date_to: '',
            time_from: '',
            time_to: '',
            pending_shipments: '',
            messages: 'all',
        }),
        [],
    );

    const applied: FilterValues = {
        search: filters.search ?? '',
        type: filters.type ?? 'all',
        status: filters.status ?? '',
        branch_id: filters.branch_id ?? '',
        delivery: filters.delivery ?? '',
        user_id: filters.user_id ?? '',
        payment_method_id: filters.payment_method_id ?? '',
        branch_service_id: filters.branch_service_id ?? '',
        date_from: filters.date_from ?? '',
        date_to: filters.date_to ?? '',
        time_from: filters.time_from ?? '',
        time_to: filters.time_to ?? '',
        pending_shipments: filters.pending_shipments ?? '',
        messages: filters.messages ?? 'all',
    };
    const f = useReportFilters(INVOICES_URL, applied, defaults, FILTERED_PROPS);

    // The super admin choosing branches narrows employees, services and payment methods to those
    // branches — as a branch manager sees them. General payment methods (without a branch) stay for
    // every branch.
    const belongsTo = (branches: string, o: NamedOption, globalOk = false) => {
        const ids = branches ? branches.split(',').map(Number) : [];
        return (
            ids.length === 0 ||
            (o.branchIds
                ? o.branchIds.length === 0 || o.branchIds.some((id) => ids.includes(id))
                : (o.branchId != null && ids.includes(o.branchId)) || (globalOk && o.branchId === null))
        );
    };
    const branchEmployees = filterOptions.employees.filter((e) => belongsTo(f.draft.branch_id, e));
    const branchPaymentMethods = filterOptions.paymentMethods.filter((m) => belongsTo(f.draft.branch_id, m, true));
    const branchServices = filterOptions.services.filter((s) => belongsTo(f.draft.branch_id, s));
    const changeBranch = (branch: string) => {
        f.setField('branch_id', branch);
        // A choice from another branch would have silently emptied the result — so it is cleared.
        (
            [
                ['user_id', filterOptions.employees, false],
                ['payment_method_id', filterOptions.paymentMethods, true],
                ['branch_service_id', filterOptions.services, false],
            ] as const
        ).forEach(([key, rows, globalOk]) => {
            const kept = f.draft[key]
                .split(',')
                .filter((id) => {
                    const row = rows.find((r) => r.id.toString() === id);
                    return !row || belongsTo(branch, row, globalOk);
                })
                .join(',');
            if (kept !== f.draft[key]) f.setField(key, kept);
        });
    };
    const toOptions = (rows: NamedOption[]) => rows.map((r) => ({ value: r.id.toString(), label: r.name }));
    /** "3,7" ← "Ahmed, Salem" for the chips. */
    const labelsOf = (value: string, options: { value: string; label: string }[]) =>
        value
            .split(',')
            .map((v) => options.find((o) => o.value === v)?.label ?? v)
            .join('، ');

    const [returnItem, setReturnItem] = useState<InvoiceListItem | null>(null);
    const [returnReason, setReturnReason] = useState('');
    const [returning, setReturning] = useState(false);
    // Task 135: one on which money was collected goes through a return request; the server makes
    // the same decision.
    const returnNeedsRequest = !!returnItem && returnItem.paidAmount - returnItem.refundedAmount > 0;
    // "Work delivered": an irreversible stamp, so it goes through a confirmation even as a quick
    // button on the row.
    const [deliverItem, setDeliverItem] = useState<InvoiceListItem | null>(null);
    const [delivering, setDelivering] = useState(false);
    // Approving the invoice from the list row (Task 88) — with a small confirmation, as it is a
    // financial decision.
    const [approveItem, setApproveItem] = useState<InvoiceListItem | null>(null);
    const [approving, setApproving] = useState(false);

    // Customer name/phone/tax editing — service invoices only, gated by
    // item.canEditCustomer. Reuses the review-queue update-customer endpoint,
    // which also registers a new customer for cash rows (no customerId). The
    // form opens in a modal via the shared InvoiceCustomerFields component.
    const [editingItem, setEditingItem] = useState<InvoiceListItem | null>(null);
    const [editData, setEditData] = useState<InvoiceCustomerFormData>({ full_name: '', phone: '', tax_number: '' });
    const [editErrors, setEditErrors] = useState<InvoiceCustomerErrors>({});
    const [savingCustomer, setSavingCustomer] = useState(false);

    function openCustomerEditor(item: InvoiceListItem) {
        setEditingItem(item);
        setEditData({
            full_name: item.customerName ?? '',
            phone: item.customerPhone ?? '',
            tax_number: item.customerTaxNumber ?? '',
        });
        setEditErrors({});
    }

    function saveCustomer() {
        if (!editingItem) return;
        setSavingCustomer(true);
        router.patch(
            serviceInvoice.updateCustomer(editingItem.id).url,
            { full_name: editData.full_name.trim(), phone: editData.phone.trim(), tax_number: editData.tax_number.trim() },
            {
                preserveScroll: true,
                onError: (e) => setEditErrors({ full_name: e.full_name, phone: e.phone, tax_number: e.tax_number }),
                onSuccess: () => {
                    setEditingItem(null);
                    setEditErrors({});
                    toast.success('تم تحديث بيانات العميل.');
                },
                onFinish: () => setSavingCustomer(false),
            },
        );
    }

    function confirmReturn() {
        if (!returnItem) return;
        setReturning(true);
        router.post(
            posService.return(returnItem.id).url,
            { reason: returnReason.trim() },
            {
                preserveScroll: true,
                onSuccess: () => toast.success(returnNeedsRequest ? 'تم رفع طلب الاسترجاع — تحت المراجعة.' : 'تم استرجاع الفاتورة.'),
                onError: (e) => toast.error((Object.values(e)[0] as string) ?? 'تعذّر استرجاع الفاتورة.'),
                onFinish: () => {
                    setReturning(false);
                    setReturnItem(null);
                    setReturnReason('');
                },
            },
        );
    }

    function confirmDeliver() {
        if (!deliverItem) return;
        setDelivering(true);
        router.post(
            serviceInvoice.deliver(deliverItem.id).url,
            {},
            {
                preserveScroll: true,
                onError: (e) => toast.error((Object.values(e)[0] as string) ?? 'تعذّر تسجيل تسليم العمل.'),
                onSuccess: () => toast.success('تم تسليم العمل.'),
                onFinish: () => {
                    setDelivering(false);
                    setDeliverItem(null);
                },
            },
        );
    }

    /**
     * Approving from the list (Task 88). An invoice missing a guard is not sent at all — the user
     * is taken to its screen, where what is missing is completed, with a message naming it. Silent
     * failure is exactly the defect fixed in commit e74d0a9.
     */
    function startApprove(item: InvoiceListItem) {
        if (item.approveBlockedReason === 'method') {
            toast.error('حدّد طريقة الدفع أولاً — فُتحت شاشة الفاتورة.');
            router.visit(`/invoices/${item.type}/${item.id}`);
            return;
        }
        if (item.approveBlockedReason === 'receipt') {
            toast.error('أرفق إيصال التحويل أولاً — فُتحت شاشة الفاتورة.');
            router.visit(`/invoices/${item.type}/${item.id}`);
            return;
        }
        setApproveItem(item);
    }

    function confirmApprove() {
        if (!approveItem) return;
        const item = approveItem;
        setApproving(true);
        router.patch(
            serviceInvoice.pay(item.id).url,
            {},
            {
                preserveScroll: true,
                onSuccess: () => toast.success(`تم اعتماد الفاتورة ${item.invoiceNumber}.`),
                onError: (e) => {
                    // The materials shortage has an acknowledgement dialog on the invoice screen —
                    // it is not repeated here.
                    if (e.materials_shortage) {
                        toast.error('يوجد عجز في خامات المخزون — أُقرّه من شاشة الفاتورة.');
                        router.visit(`/invoices/${item.type}/${item.id}`);
                        return;
                    }
                    toast.error((Object.values(e)[0] as string) ?? 'تعذّر اعتماد الفاتورة.');
                },
                onFinish: () => {
                    setApproving(false);
                    setApproveItem(null);
                },
            },
        );
    }


    const modalActiveCount = MODAL_KEYS.filter((key) => f.isActive(key)).length;

    const chips: FilterChip[] = [];
    // No chips for the search box or the date range — both stay visible above.
    if (f.isActive('type')) {
        const label = availableTypes.find((t) => t.value === applied.type)?.label ?? applied.type;
        chips.push({ key: 'type', label: `النوع: ${label}`, onRemove: () => f.remove('type') });
    }
    // The multi-select fields: one chip for each, with all its values.
    (
        [
            ['branch_id', 'الفرع', toOptions(branches ?? [])],
            ['status', 'الحالة', statusOptions],
            ['delivery', 'التسليم', DELIVERY_OPTIONS],
            ['user_id', 'الموظف', toOptions(filterOptions.employees)],
            ['branch_service_id', 'الخدمة', toOptions(filterOptions.services)],
            ['payment_method_id', 'طريقة الدفع', toOptions(filterOptions.paymentMethods)],
        ] as const
    ).forEach(([key, prefix, options]) => {
        if (f.isActive(key)) chips.push({ key, label: `${prefix}: ${labelsOf(applied[key], options)}`, onRemove: () => f.remove(key) });
    });
    // Task 114: a single chip for the hours, removing both ends together.
    if (f.isActive('time_from') || f.isActive('time_to')) {
        const label = `الساعة: ${applied.time_from || '00:00'} – ${applied.time_to || '23:59'}`;
        chips.push({ key: 'time', label, onRemove: () => f.replaceMany({ time_from: '', time_to: '' }) });
    }
    if (f.isActive('messages')) {
        chips.push({ key: 'messages', label: 'عليها ملاحظات', onRemove: () => f.remove('messages') });
    }
    if (f.isActive('pending_shipments')) {
        chips.push({ key: 'pending_shipments', label: 'طلبات توصيل بانتظار الاعتماد', onRemove: () => f.remove('pending_shipments') });
    }

    const columns = useMemo<ColumnDef<InvoiceListItem>[]>(
        () => [
            {
                key: 'invoiceNumber',
                header: 'رقم الفاتورة',
                // Task 194: two lines at most when the column narrows — a single break before the
                // sequence (SINV-016- / 01985), not at every dash (Task 184: three lines).
                cell: (item) => {
                    const cut = item.invoiceNumber.lastIndexOf('-') + 1;
                    return (
                        <span className="inline-flex items-center gap-1.5">
                            <Link href={`/invoices/${item.type}/${item.id}`} className="text-foreground font-medium hover:underline" dir="ltr">
                                <span className="whitespace-nowrap">{item.invoiceNumber.slice(0, cut)}</span>
                                <wbr />
                                <span className="whitespace-nowrap">{item.invoiceNumber.slice(cut)}</span>
                            </Link>
                            {/* Task 100: unread internal messages on the invoice */}
                            {item.unreadMessages > 0 && (
                                <span
                                    className="inline-flex items-center gap-0.5 rounded-full bg-sky-100 px-1.5 text-xs font-medium text-sky-700 tabular-nums dark:bg-sky-950 dark:text-sky-300"
                                    title={`${item.unreadMessages} رسالة داخلية غير مقروءة`}
                                >
                                    <MessageSquare className="size-3" aria-hidden />
                                    {item.unreadMessages}
                                </span>
                            )}
                        </span>
                    );
                },
            },
            {
                key: 'type',
                header: 'النوع',
                cell: (item) => (
                    <div className="flex flex-col items-start gap-1.5">
                        <Badge variant="outline" className={TYPE_COLORS[item.lineMix ?? item.type]}>
                            {item.typeLabel}
                        </Badge>
                        {item.serviceNames.length > 0 && (
                            <div className="flex flex-wrap gap-1">
                                {item.serviceNames.map((name) => (
                                    <Badge key={name} variant="outline" className="border-border bg-muted/60 text-muted-foreground">
                                        {name}
                                    </Badge>
                                ))}
                            </div>
                        )}
                    </div>
                ),
            },
            {
                key: 'createdAt',
                header: 'التاريخ',
                className: 'whitespace-nowrap',
                // Task 194: a numeric one is narrower than "20 October 2026".
                cell: (item) => <span>{formatDateNumeric(item.createdAt)}</span>,
            },
            {
                key: 'deliveryAt',
                header: 'موعد التسليم',
                cell: (item) =>
                    item.deliveryAt || item.deliveredAt ? (
                        <DeliveryBadge
                            deliveryAt={item.deliveryAt}
                            deliveryStatus={item.deliveryStatus}
                            deliveredAt={item.deliveredAt}
                            showLabel
                        />
                    ) : (
                        <span className="text-muted-foreground">—</span>
                    ),
            },
            {
                key: 'customerName',
                header: 'العميل',
                cell: (item) => (
                    <div className="group flex items-start justify-start gap-1.5">
                        {/* Task 184/194: break-words, not anywhere — anywhere brings the minimum
                            width down to one letter, so the table squeezes the column until a word
                            splits in half. The minimum width keeps the name whole, and a long one
                            without spaces wraps. */}
                        <div className="min-w-36 break-words md:max-w-56">
                            {item.customerName ? <span>{item.customerName}</span> : <span className="text-muted-foreground">عميل نقدي</span>}
                            {item.customerPhone && (
                                <div className="text-muted-foreground text-xs">
                                    {item.customerPhone}
                                </div>
                            )}
                        </div>
                        {/* Hover reveals nothing on a touch screen, so the pencil stays
                            visible until md, where a pointer is likely. */}
                        {item.canEditCustomer && (
                            <Button
                                variant="ghost"
                                size="icon"
                                className="size-9 shrink-0 focus-visible:opacity-100 md:size-6 md:opacity-0 md:group-hover:opacity-100"
                                aria-label={item.customerId ? 'تعديل بيانات العميل' : 'إضافة عميل'}
                                title={item.customerId ? 'تعديل بيانات العميل' : 'إضافة عميل'}
                                onClick={() => openCustomerEditor(item)}
                            >
                                {item.customerId ? <Pencil className="h-3.5 w-3.5" /> : <UserPlus className="h-3.5 w-3.5" />}
                            </Button>
                        )}
                    </div>
                ),
            },
            {
                key: 'employeeName',
                header: 'منشئ الفاتورة',
                className: 'whitespace-nowrap',
                cell: (item) => item.employeeName ?? <span className="text-muted-foreground">—</span>,
            },
            ...(isSuperAdmin
                ? [
                      {
                          key: 'branchName',
                          header: 'الفرع',
                          // Task 194: two lines instead of one wide line that takes the customer's
                          // width.
                          cell: (item: InvoiceListItem) =>
                              item.branchName ? (
                                  <span className="line-clamp-2 max-w-40" title={item.branchName}>
                                      {item.branchName}
                                  </span>
                              ) : (
                                  <span className="text-muted-foreground">—</span>
                              ),
                      },
                  ]
                : []),
            {
                key: 'totalAmount',
                header: 'الإجمالي',
                className: 'whitespace-nowrap',
                cell: (item) => (
                    <span className="font-semibold tabular-nums" dir="ltr">
                        {formatCurrency(item.totalAmount)}
                    </span>
                ),
            },
            ...(showsMaterials
                ? [
                      {
                          key: 'materialsTotal',
                          header: 'تكلفة الخامات',
                          className: 'whitespace-nowrap',
                          cell: (item: InvoiceListItem) =>
                              item.materialsTotal == null ? (
                                  <span className="text-muted-foreground">—</span>
                              ) : (
                                  <span className="tabular-nums" dir="ltr">
                                      {formatCurrency(item.materialsTotal)}
                                  </span>
                              ),
                      },
                  ]
                : []),
            ...(showsCommission
                ? [
                      {
                          key: 'commission',
                          header: 'عمولة الموظف',
                          className: 'whitespace-nowrap',
                          cell: (item: InvoiceListItem) =>
                              item.commission == null ? (
                                  <span className="text-muted-foreground">—</span>
                              ) : (
                                  <span className="tabular-nums" dir="ltr" title="المستحق بقدر المبلغ المحصّل">
                                      {formatCurrency(item.commission)}
                                  </span>
                              ),
                      },
                  ]
                : []),
            {
                key: 'paymentMethodName',
                header: 'طريقة الدفع',
                // Task 136: multiple payments join their methods with "+", so the text wraps onto
                // two lines instead of stretching the table.
                className: 'min-w-40 max-w-56 whitespace-normal',
                cell: (item) => (
                    <span className={cn('line-clamp-2 leading-snug', !item.paymentMethodName && 'text-muted-foreground')} title={item.paymentMethodName ?? undefined}>
                        {item.paymentMethodName ?? '—'}
                    </span>
                ),
            },
            {
                key: 'remainingAmount',
                header: 'المتبقي',
                className: 'whitespace-nowrap',
                cell: (item) =>
                    item.remainingAmount > 0 ? (
                        <span className="font-semibold text-amber-700 tabular-nums dark:text-amber-400" dir="ltr">
                            {formatCurrency(item.remainingAmount)}
                        </span>
                    ) : (
                        <span className="text-muted-foreground">—</span>
                    ),
            },
            {
                key: 'status',
                header: 'الحالة',
                className: 'whitespace-nowrap',
                cell: (item) => {
                    const badge = (
                        <Badge variant="outline" className={INVOICE_STATUS_COLORS[item.status]}>
                            {item.statusLabel}
                        </Badge>
                    );

                    // A rejected invoice carries its reason on the badge, so the
                    // employee sees why without opening the invoice.
                    const primary =
                        item.status === 'cancelled' && item.cancellationReason ? (
                            <TooltipProvider delayDuration={100}>
                                <Tooltip>
                                    <TooltipTrigger asChild>
                                        <span className="inline-flex cursor-help items-center gap-1">
                                            {badge}
                                            <Info className="text-muted-foreground h-3.5 w-3.5" aria-hidden />
                                            <span className="sr-only">سبب الإلغاء: {item.cancellationReason}</span>
                                        </span>
                                    </TooltipTrigger>
                                    <TooltipContent className="max-w-xs whitespace-pre-line">سبب الإلغاء: {item.cancellationReason}</TooltipContent>
                                </Tooltip>
                            </TooltipProvider>
                        ) : (
                            badge
                        );

                    // A partial refund deliberately does not change the status — the invoice stays
                    // standing and counted in sales, and its refund row alone is subtracted.
                    // Without this label the refund would pass silently in the list. A full refund,
                    // however, flips the status itself to "returned", which makes the label
                    // unnecessary.
                    const partialRefund = item.refundedAmount > 0 && item.status !== 'returned';

                    if (!partialRefund && !item.hasPendingReturnRequest) {
                        return primary;
                    }

                    return (
                        <div className="flex flex-col items-start gap-1">
                            {primary}
                            {partialRefund && (
                                <Badge variant="outline" className="border-rose-200 bg-rose-50 text-rose-700 dark:border-rose-900 dark:bg-rose-950 dark:text-rose-300">
                                    مرتجع جزئي · {formatCurrency(item.refundedAmount)}
                                </Badge>
                            )}
                            {/* Task 148 */}
                            {item.hasPendingReturnRequest && (
                                <Badge variant="outline" className="border-amber-200 bg-amber-50 text-amber-700 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-300">
                                    طلب استرجاع — تحت المراجعة
                                </Badge>
                            )}
                        </div>
                    );
                },
            },
            {
                key: 'actions',
                header: '',
                headerClassName: 'w-32',
                cell: (item) => {
                    // "View" and the most important action (approve, otherwise deliver) are
                    // visible; the rest are in a ⋯ menu, so the column neither widens nor gets
                    // clipped however many permissions come together.
                    const quickDeliver = item.canDeliver && !item.canApprove;
                    const hasMenu = canPrint || (item.canDeliver && !quickDeliver) || item.canEdit || item.canReturn || item.returnLocked;

                    return (
                        <div className="flex items-center gap-1.5">
                            <Button variant="outline" size="sm" className={ACTION_BUTTON} asChild>
                                <Link href={`/invoices/${item.type}/${item.id}`} aria-label="عرض" title="عرض">
                                    <Eye className="h-3.5 w-3.5" />
                                </Link>
                            </Button>
                            {/* Approving an unsettled invoice from the list (Task 88). */}
                            {item.canApprove && (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    className={cn(ACTION_BUTTON, 'text-green-700 hover:text-green-800 dark:text-green-400')}
                                    aria-label="اعتماد الفاتورة"
                                    title={
                                        item.approveBlockedReason === 'method'
                                            ? 'ينقصها تحديد طريقة الدفع'
                                            : item.approveBlockedReason === 'receipt'
                                              ? 'ينقصها إيصال التحويل'
                                              : 'اعتماد الفاتورة'
                                    }
                                    onClick={() => startApprove(item)}
                                >
                                    <CheckCircle2 className="h-3.5 w-3.5" />
                                </Button>
                            )}
                            {/* A quick button for live service invoices whose work has not been delivered yet (Task 31). */}
                            {quickDeliver && (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    className={cn(ACTION_BUTTON, 'text-green-700 hover:text-green-800 dark:text-green-400')}
                                    aria-label="تم تسليم العمل"
                                    title="تم تسليم العمل"
                                    onClick={() => setDeliverItem(item)}
                                >
                                    <PackageCheck className="h-3.5 w-3.5" />
                                </Button>
                            )}
                            {hasMenu && (
                                <DropdownMenu dir="rtl">
                                    <DropdownMenuTrigger asChild>
                                        <Button variant="outline" size="sm" className={ACTION_BUTTON} aria-label="إجراءات أخرى" title="إجراءات أخرى">
                                            <MoreHorizontal className="h-3.5 w-3.5" />
                                        </Button>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="end" className="min-w-44">
                                        {canPrint && (
                                            <DropdownMenuItem asChild>
                                                <a href={`/invoices/${item.type}/${item.id}/print?format=a4`} target="_blank" rel="noreferrer">
                                                    <Printer /> طباعة
                                                </a>
                                            </DropdownMenuItem>
                                        )}
                                        {item.canDeliver && !quickDeliver && (
                                            <DropdownMenuItem onSelect={() => setDeliverItem(item)}>
                                                <PackageCheck /> تم تسليم العمل
                                            </DropdownMenuItem>
                                        )}
                                        {item.canEdit && (
                                            <DropdownMenuItem asChild>
                                                <Link href={(item.type === 'product' ? posProduct : posService).edit(item.id).url}>
                                                    <Pencil /> تعديل
                                                </Link>
                                            </DropdownMenuItem>
                                        )}
                                        {(item.canReturn || item.returnLocked) && <DropdownMenuSeparator />}
                                        {item.canReturn && (
                                            <DropdownMenuItem className="text-destructive focus:text-destructive" onSelect={() => setReturnItem(item)}>
                                                <Undo2 /> استرجاع الفاتورة
                                            </DropdownMenuItem>
                                        )}
                                        {item.returnLocked && (
                                            <DropdownMenuItem disabled>
                                                <Undo2 /> مُرتجعة بالفعل
                                            </DropdownMenuItem>
                                        )}
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            )}
                        </div>
                    );
                },
            },
        ],
        [isSuperAdmin, canPrint, showsMaterials, showsCommission],
    );

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="p-4 md:p-6">
                <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
                    <h1 className="text-xl font-bold md:text-2xl">الفواتير</h1>
                    <FilterModal
                        open={f.open}
                        onOpenChange={f.onOpenChange}
                        onApply={f.apply}
                        onReset={f.reset}
                        activeCount={modalActiveCount}
                        title="تصفية الفواتير"
                    >
                        {availableTypes.length > 1 && (
                            <FilterSelect
                                label="النوع"
                                value={f.draft.type}
                                onChange={(v) => f.setField('type', v)}
                                allLabel="كل الأنواع"
                                options={availableTypes}
                            />
                        )}
                        {branches && (
                            <FilterMultiSelect
                                collapsible
                                label="الفرع"
                                value={f.draft.branch_id}
                                onChange={changeBranch}
                                allLabel="كل الفروع"
                                options={toOptions(branches)}
                            />
                        )}
                        <FilterMultiSelect
                            collapsible
                            label="الحالة"
                            value={f.draft.status}
                            onChange={(v) => f.setField('status', v)}
                            allLabel="كل الحالات"
                            options={statusOptions}
                        />
                        <FilterMultiSelect
                            collapsible
                            label="الموظف"
                            value={f.draft.user_id}
                            onChange={(v) => f.setField('user_id', v)}
                            allLabel="كل الموظفين"
                            options={toOptions(branchEmployees)}
                        />
                        {/* A service concerns service invoices, so choosing it excludes product invoices. More than one service = any of them. */}
                        <FilterMultiSelect
                            collapsible
                            label="نوع الخدمة"
                            value={f.draft.branch_service_id}
                            onChange={(v) => f.setField('branch_service_id', v)}
                            allLabel="كل الخدمات"
                            options={branchServices.map((s) => ({
                                value: s.id.toString(),
                                // The branch name goes with the service unless a single branch is
                                // chosen.
                                label: f.draft.branch_id && !f.draft.branch_id.includes(',') ? s.serviceName : s.name,
                            }))}
                        />
                        <FilterMultiSelect
                            collapsible
                            label="طريقة الدفع"
                            value={f.draft.payment_method_id}
                            onChange={(v) => f.setField('payment_method_id', v)}
                            allLabel="كل الطرق"
                            options={toOptions(branchPaymentMethods)}
                        />
                        <FilterMultiSelect
                            collapsible
                            label="موعد التسليم"
                            value={f.draft.delivery}
                            onChange={(v) => f.setField('delivery', v)}
                            allLabel="كل المواعيد"
                            options={DELIVERY_OPTIONS}
                        />
                        <FilterSelect
                            label="الملاحظات"
                            value={f.draft.messages}
                            onChange={(v) => f.setField('messages', v)}
                            allLabel="كل الفواتير"
                            options={MESSAGES_OPTIONS}
                        />
                        {/* Task 114: the same hours of every day in the range, by the invoice's creation time. */}
                        <FilterField label="من الساعة" htmlFor="filter-time-from">
                            <Input id="filter-time-from" type="time" value={f.draft.time_from} onChange={(e) => f.setField('time_from', e.target.value)} />
                        </FilterField>
                        <FilterField label="إلى الساعة" htmlFor="filter-time-to">
                            <Input id="filter-time-to" type="time" value={f.draft.time_to} onChange={(e) => f.setField('time_to', e.target.value)} />
                        </FilterField>
                    </FilterModal>
                </div>

                <Card className="mb-6 flex flex-wrap items-end justify-between gap-x-6 gap-y-4 border px-4 py-3.5">
                    <FilterSearch filters={f} value={applied.search} placeholder="رقم الفاتورة، العميل أو جواله، الموظف..." />
                    <DateRangeBar filters={f} from={applied.date_from} to={applied.date_to} fromKey="date_from" toKey="date_to" />
                </Card>

                <ActiveFilterChips chips={chips} />

                <DataTable
                    rowOffset={Number(items.meta.from ?? 1) - 1}
                    columns={columns}
                    data={items.data}
                    keyExtractor={(item) => `${item.type}-${item.id}`}
                    rowClassName={(item) =>
                        item.status === 'returned' ? 'bg-red-50 hover:bg-red-100/70 dark:bg-red-950/30 dark:hover:bg-red-950/50' : undefined
                    }
                    // Task 169: an empty first cell for the serial column, then a cell per column —
                    // so the branch column, which shows for the super admin alone, does not shift
                    // the amounts off their columns.
                    footer={
                        <TableRow>
                            <TableCell />
                            {columns.map((col) => (
                                <TableCell key={col.key} className="font-bold whitespace-nowrap tabular-nums">
                                    {col.key === 'invoiceNumber' && 'الإجمالي'}
                                    {col.key === 'totalAmount' && <span dir="ltr">{formatCurrency(totals.total)}</span>}
                                    {col.key === 'materialsTotal' && <span dir="ltr">{formatCurrency(totals.materials ?? 0)}</span>}
                                    {col.key === 'commission' && <span dir="ltr">{formatCurrency(totals.commission ?? 0)}</span>}
                                    {col.key === 'remainingAmount' && (
                                        <span className="text-amber-700 dark:text-amber-400" dir="ltr">
                                            {formatCurrency(totals.remaining)}
                                        </span>
                                    )}
                                </TableCell>
                            ))}
                        </TableRow>
                    }
                />

                <TablePagination
                    currentPage={items.meta.current_page as number}
                    totalPages={items.meta.last_page as number}
                    totalItems={items.meta.total as number}
                    from={items.meta.from as number}
                    to={items.meta.to as number}
                    onPageChange={(page) => {
                        router.reload({ data: { page }, only: FILTERED_PROPS });
                    }}
                />
            </div>

            <Dialog open={!!editingItem} onOpenChange={(open) => !open && !savingCustomer && setEditingItem(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{editingItem?.customerId ? 'تعديل بيانات العميل' : 'إضافة عميل للفاتورة'}</DialogTitle>
                        <DialogDescription>
                            الفاتورة {editingItem?.invoiceNumber}
                            {editingItem && !editingItem.customerId ? ' — عميل نقدي غير مسجَّل، أدخل الاسم ورقم الجوال لتسجيله.' : ''}
                        </DialogDescription>
                    </DialogHeader>
                    <InvoiceCustomerFields
                        idPrefix="invoice-customer"
                        data={editData}
                        onChange={(field, value) => setEditData((prev) => ({ ...prev, [field]: value }))}
                        errors={editErrors}
                        disabled={savingCustomer}
                        autoFocus
                    />
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setEditingItem(null)} disabled={savingCustomer}>
                            إلغاء
                        </Button>
                        <Button onClick={saveCustomer} disabled={savingCustomer}>
                            {savingCustomer && <Loader2 className="size-4 animate-spin" />} حفظ
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={!!deliverItem} onOpenChange={(open) => !open && !delivering && setDeliverItem(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>تم تسليم العمل</DialogTitle>
                        <DialogDescription>
                            تُختم الفاتورة {deliverItem?.invoiceNumber} بأن عملها سُلّم للعميل الآن، فتصير حالة موعد التسليم «تم تسليم العمل». لا
                            يتغيّر شيء في مبلغ الفاتورة ولا في حالتها المالية.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeliverItem(null)} disabled={delivering}>
                            تراجع
                        </Button>
                        <Button className="bg-green-600 text-white hover:bg-green-700" onClick={confirmDeliver} disabled={delivering}>
                            {delivering ? <Loader2 className="size-4 animate-spin" /> : <PackageCheck className="size-4" />} تأكيد التسليم
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={!!approveItem} onOpenChange={(open) => !open && !approving && setApproveItem(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>اعتماد الفاتورة</DialogTitle>
                        <DialogDescription>
                            تُعتمد الفاتورة {approveItem?.invoiceNumber} بكامل قيمتها {approveItem ? formatCurrency(approveItem.totalAmount) : ''}
                            {approveItem?.customerName ? ` للعميل ${approveItem.customerName}` : ''} بطريقة الدفع «{approveItem?.paymentMethodName}»، فتصير
                            حالتها «مدفوعة» وتُقيَّد عمولاتها ونقاط ولائها وتُخصم خاماتها من المخزون.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setApproveItem(null)} disabled={approving}>
                            تراجع
                        </Button>
                        <Button className="bg-green-600 text-white hover:bg-green-700" onClick={confirmApprove} disabled={approving}>
                            {approving ? <Loader2 className="size-4 animate-spin" /> : <CheckCircle2 className="size-4" />} تأكيد الاعتماد
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={!!returnItem} onOpenChange={(open) => !open && !returning && setReturnItem(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{returnNeedsRequest ? 'طلب استرجاع الفاتورة' : 'استرجاع الفاتورة'}</DialogTitle>
                        <DialogDescription>
                            {returnNeedsRequest
                                ? `حُصِّل من الفاتورة ${returnItem?.invoiceNumber} مبلغ، فيُرفع طلب استرجاع يعتمده المحاسب أو الإدارة ويحدّد طريقة ردّ المبلغ للعميل. لا تتغيّر الفاتورة حتى يُعتمد الطلب.`
                                : `تبقى الفاتورة ${returnItem?.invoiceNumber} ظاهرة في القوائم بحالة «مرتجع» ولا تُحذف، مع عكس العمولة غير المدفوعة واسترجاع أي نقاط مستبدلة. لا يمكن التراجع عن هذا الإجراء.`}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-1">
                        <label htmlFor="return-reason" className="text-sm font-medium">
                            سبب الاسترجاع <span className="text-muted-foreground font-normal">(اختياري)</span>
                        </label>
                        <textarea
                            id="return-reason"
                            rows={3}
                            value={returnReason}
                            onChange={(e) => setReturnReason(e.target.value)}
                            placeholder="سبب استرجاع الفاتورة..."
                            disabled={returning}
                            className="border-input bg-background ring-offset-background placeholder:text-muted-foreground focus-visible:ring-ring flex min-h-[80px] w-full rounded-md border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50"
                        />
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setReturnItem(null)} disabled={returning}>
                            تراجع
                        </Button>
                        <Button variant="destructive" onClick={confirmReturn} disabled={returning}>
                            <Undo2 className="size-4" /> {returnNeedsRequest ? 'رفع الطلب' : 'تأكيد الاسترجاع'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
