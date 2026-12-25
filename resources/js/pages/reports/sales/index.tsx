import { DataTable, type ColumnDef } from '@/components/data-table';
import { ActiveFilterChips, namesOf, type FilterChip } from '@/components/reports/active-filter-chips';
import DateRangeBar from '@/components/reports/date-range-bar';
import { FilterMultiSelect, FilterSelect } from '@/components/reports/filter-fields';
import { FilterModal } from '@/components/reports/filter-modal';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { TableCell, TableRow } from '@/components/ui/table';
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/components/ui/tooltip';
import { useReportFilters, type FilterValues } from '@/hooks/use-report-filters';
import AppLayout from '@/layouts/app-layout';
import { formatCurrency, formatDate, formatDateNumeric, formatDateTimeNumeric } from '@/lib/utils';
import { ReportExportButton } from '@/components/report-export-button';
import { type BreadcrumbItem, type SharedData } from '@/types';
import {
    type SalesReportBranchRow,
    type SalesReportDayRow,
    type SalesReportEmployeeRow,
    type SalesReportFilters,
    type SalesReportMethodInvoice,
    type SalesReportPaymentMethodRow,
    type SalesReportSettlement,
    type SalesReportTotals,
    type SalesReportTypeRow,
} from '@/types/sales-report';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { Bike, CreditCard, FileArchive, Info, Paperclip, Percent, PiggyBank, Receipt, TrendingUp, Undo2, Upload, Wallet } from 'lucide-react';
import { useMemo, useRef } from 'react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'تقرير المبيعات', href: '/reports/sales' }];

const REPORT_URL = '/reports/sales';

const TYPE_LABELS: Record<string, string> = { product: 'منتجات', service: 'خدمات' };

const EMPTY_STATE = <span className="text-muted-foreground">لا توجد بيانات مطابقة للتصفية</span>;

const typeColumns: ColumnDef<SalesReportTypeRow>[] = [
    { key: 'label', header: 'النوع', className: 'font-medium', cell: (row) => row.label },
    { key: 'count', header: 'عدد الفواتير', cell: (row) => row.count },
    { key: 'subtotal', header: 'قبل الخصم', cell: (row) => formatCurrency(row.subtotal) },
    { key: 'discounts', header: 'الخصومات', className: 'text-amber-600', cell: (row) => formatCurrency(row.discounts) },
    { key: 'vat', header: 'الضريبة', className: 'text-muted-foreground', cell: (row) => formatCurrency(row.vat) },
    // Task 93: shipping is a separate column so it is not read as service revenue.
    { key: 'shipping', header: 'التوصيل', className: 'text-muted-foreground', cell: (row) => formatCurrency(row.shipping) },
    { key: 'refunds', header: 'المرتجعات', className: 'text-rose-600', cell: (row) => formatCurrency(row.refunds) },
    { key: 'total', header: 'الإجمالي', className: 'font-semibold text-green-600', cell: (row) => formatCurrency(row.total) },
];

const breakdownColumns = (nameHeader: string): ColumnDef<BreakdownRow>[] => [
    { key: 'name', header: nameHeader, className: 'font-medium', cell: (row) => row.name },
    { key: 'count', header: 'عدد الفواتير', cell: (row) => row.count },
    { key: 'total', header: 'الإجمالي', className: 'font-medium', cell: (row) => formatCurrency(row.total) },
];

/**
 * Tasks 97 and 110 — only what was paid **from the cashier's drawer** is subtracted, and from
 * **cash alone**; an expense transferred from the company account does not touch it. The number is
 * a cash flow, not an accounting profit.
 */
const CASH_HINT = 'المحصَّل نقداً ناقص المصروفات المدفوعة من الكاشير — مصروفات التحويل البنكي لا تُخصم من النقد. ليس ربحاً صافياً.';

/**
 * Task 120 — it does not equal the remaining cash minus something: that one subtracts cash expenses
 * alone.
 */
const NET_HINT = 'الإجمالي ناقص كل المصروفات (نقداً وتحويلاً) — بخلاف «المتبقي من النقد» الذي يطرح مصروفات الكاشير وحدها من النقد.';

/** A column header carrying its explanation in a tooltip. */
function HintedHeader({ label, hint }: { label: string; hint: string }) {
    return (
        <TooltipProvider delayDuration={100}>
            <Tooltip>
                <TooltipTrigger asChild>
                    <span className="inline-flex cursor-help items-center gap-1">
                        {label}
                        <Info className="text-muted-foreground size-3.5" aria-hidden />
                        <span className="sr-only">{hint}</span>
                    </span>
                </TooltipTrigger>
                <TooltipContent className="max-w-xs">{hint}</TooltipContent>
            </Tooltip>
        </TooltipProvider>
    );
}

function Remaining({ value }: { value: number }) {
    return <span className={value < 0 ? 'text-rose-600' : 'text-green-600'}>{formatCurrency(value)}</span>;
}

const dayColumns: ColumnDef<SalesReportDayRow>[] = [
    { key: 'date', header: 'التاريخ', cell: (row) => formatDate(row.date) },
    { key: 'count', header: 'عدد الفواتير', cell: (row) => row.count },
    { key: 'total', header: 'الإجمالي', className: 'font-medium', cell: (row) => formatCurrency(row.total) },
    { key: 'cash', header: 'منها نقداً', cell: (row) => formatCurrency(row.cash) },
    {
        key: 'expenses',
        header: 'المصروفات',
        className: 'text-amber-600',
        cell: (row) => formatCurrency(row.expenses),
    },
    {
        key: 'cashRemaining',
        header: <HintedHeader label="المتبقي من النقد" hint={CASH_HINT} />,
        className: 'font-semibold',
        cell: (row) => <Remaining value={row.cashRemaining} />,
    },
    {
        key: 'net',
        header: <HintedHeader label="الصافي" hint={NET_HINT} />,
        className: 'font-semibold',
        cell: (row) => <Remaining value={row.net} />,
    },
];

interface Props {
    totals: SalesReportTotals;
    byType: SalesReportTypeRow[];
    byDay: SalesReportDayRow[];
    byEmployee: SalesReportEmployeeRow[];
    byPaymentMethod: SalesReportPaymentMethodRow[];
    /** Task 178 — deferred: each method's events keyed by methodId (0 = unspecified) */
    methodInvoices?: Record<number, SalesReportMethodInvoice[]>;
    byBranch: SalesReportBranchRow[];
    filters: SalesReportFilters;
    /** Today — the date fields' cleared value, since the report opens on today. */
    defaultDate: string;
    branches: { id: number; name: string }[];
    isSuperAdmin: boolean;
    settlement: SalesReportSettlement | null;
}

export default function SalesReportIndex({
    totals,
    byType,
    byDay,
    byEmployee,
    byPaymentMethod,
    methodInvoices,
    byBranch,
    filters,
    defaultDate,
    branches,
    isSuperAdmin,
    settlement,
}: Props) {
    const canPickBranch = isSuperAdmin && branches.length > 0;

    // Today is the cleared state of the date fields, so an untouched report shows
    // no date chips and clearing one snaps that end back to today.
    const defaults = useMemo<FilterValues>(
        () => ({ from: defaultDate, to: defaultDate, branch: '', type: 'all' }),
        [defaultDate],
    );

    const applied: FilterValues = {
        from: filters.from ?? defaultDate,
        to: filters.to ?? defaultDate,
        branch: filters.branch ?? '',
        type: filters.type ?? 'all',
    };
    const f = useReportFilters(REPORT_URL, applied, defaults);

    const qs = new URLSearchParams(f.appliedQuery).toString();
    const exportUrl = `${REPORT_URL}/export${qs ? `?${qs}` : ''}`;
    // Task 106: the period's receipts with the same filters, and a payment method row has its own
    // method.
    const receiptsUrl = (methodId?: number) =>
        `${REPORT_URL}/receipts?${new URLSearchParams({ ...f.appliedQuery, ...(methodId ? { payment_method: String(methodId) } : {}) })}`;
    const { error, success, auth } = usePage<SharedData>().props;
    // Task 125: the auditor views and neither downloads receipts nor uploads the settlement file.
    const isAuditor = auth.role === 'auditor';

    // No chips for from/to — the range is always visible in the bar above.
    const chips: FilterChip[] = [];
    if (f.isActive('branch')) {
        chips.push({ key: 'branch', label: `الفرع: ${namesOf(branches, applied.branch)}`, onRemove: () => f.remove('branch') });
    }
    if (f.isActive('type'))
        chips.push({ key: 'type', label: `النوع: ${TYPE_LABELS[applied.type] ?? applied.type}`, onRemove: () => f.remove('type') });

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="تقرير المبيعات" />
            <div className="p-4 md:p-6">
                <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
                    <h1 className="text-xl font-bold md:text-2xl">تقرير المبيعات</h1>
                    <div className="flex items-center gap-2">
                        <FilterModal open={f.open} onOpenChange={f.onOpenChange} onApply={f.apply} onReset={f.reset} activeCount={f.activeCount}>
                            {canPickBranch && (
                                <FilterMultiSelect
                                    label="الفرع"
                                    value={f.draft.branch}
                                    onChange={(v) => f.setField('branch', v)}
                                    allLabel="كل الفروع"
                                    searchPlaceholder="ابحث عن فرع..."
                                    options={branches.map((b) => ({ value: b.id.toString(), label: b.name }))}
                                    className="sm:col-span-2"
                                />
                            )}
                            <FilterSelect
                                label="النوع"
                                value={f.draft.type}
                                onChange={(v) => f.setField('type', v)}
                                options={[
                                    { value: 'product', label: 'منتجات' },
                                    { value: 'service', label: 'خدمات' },
                                ]}
                            />
                        </FilterModal>
                        <ReportExportButton href={exportUrl} disabled={totals.invoiceCount === 0} />
                        {!isAuditor && (
                            <Button asChild variant="outline" disabled={totals.invoiceCount === 0}>
                                <a href={receiptsUrl()}>
                                    <FileArchive className="size-4" /> تنزيل جميع الإيصالات
                                </a>
                            </Button>
                        )}
                    </div>
                </div>

                <div className="mb-6">
                    <DateRangeBar filters={f} from={applied.from} to={applied.to} />
                </div>

                <ActiveFilterChips chips={chips} />

                {/* Downloading receipts comes back here with a message when there are no files, or when it is handed to the queue. */}
                {typeof error === 'string' && <p role="alert" className="mb-6 text-sm text-rose-600">{error}</p>}
                {typeof success === 'string' && <p role="status" className="mb-6 text-sm text-emerald-600">{success}</p>}

                {/* Summary tiles */}
                {/* Five tracks would squeeze the currency figures at lg, where the
                    content column is only ~712px wide beside the sidebar. */}
                <div className="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5">
                    <SummaryCard icon={<Receipt className="size-4" />} label="عدد الفواتير" value={totals.invoiceCount.toLocaleString('ar')} />
                    <SummaryCard icon={<TrendingUp className="size-4" />} label="قبل الخصم" value={formatCurrency(totals.subtotal)} />
                    <SummaryCard
                        icon={<Percent className="size-4" />}
                        label="الخصومات"
                        value={formatCurrency(totals.discounts)}
                        valueClass="text-amber-600"
                    />
                    <SummaryCard
                        icon={<CreditCard className="size-4" />}
                        label="الضريبة"
                        value={formatCurrency(totals.vat)}
                        valueClass="text-muted-foreground"
                    />
                    {/* Task 93: a card shown only for a branch that delivers — a branch without
                        delivery does not have its grid crowded by a card that is always zero. */}
                    {totals.shipping > 0 && (
                        <SummaryCard
                            icon={<Bike className="size-4" />}
                            label="جملة التوصيل"
                            value={formatCurrency(totals.shipping)}
                            valueClass="text-muted-foreground"
                        />
                    )}
                    {/* A card shown only when there are refunds, so the grid stays at five cards in
                        the common case and the currency numbers are not squeezed. */}
                    {totals.refunds > 0 && (
                        <SummaryCard
                            icon={<Undo2 className="size-4" />}
                            label="المرتجعات"
                            value={formatCurrency(totals.refunds)}
                            valueClass="text-rose-600"
                        />
                    )}
                    <SummaryCard
                        icon={<Wallet className="size-4" />}
                        label="صافي المبيعات"
                        value={formatCurrency(totals.total)}
                        valueClass="text-green-600"
                    />
                    {/* Task 87/97: two cards matching the expenses and remaining cash columns, so
                        the user does not read a number in the table whose total they cannot find
                        above. */}
                    <SummaryCard
                        icon={<Receipt className="size-4" />}
                        label="المصروفات"
                        value={formatCurrency(totals.expenses)}
                        valueClass="text-amber-600"
                    />
                    <SummaryCard
                        icon={<PiggyBank className="size-4" />}
                        label="متبقي النقد"
                        value={formatCurrency(totals.cashRemaining)}
                        valueClass={totals.cashRemaining < 0 ? 'text-rose-600' : 'text-green-600'}
                        hint={CASH_HINT}
                    />
                </div>

                {/* By type */}
                <Card className="mb-6">
                    <CardHeader>
                        <CardTitle>المبيعات حسب النوع</CardTitle>
                    </CardHeader>
                    <CardContent className="p-0">
                        <DataTable
                            className="rounded-none bg-transparent shadow-none"
                            columns={typeColumns}
                            data={byType}
                            keyExtractor={(row) => row.type}
                            emptyState={EMPTY_STATE}
                            footer={
                                <TableRow>
                                    <TableCell />
                                    <TableCell className="font-bold">الإجمالي</TableCell>
                                    <TableCell className="font-bold">{totals.invoiceCount}</TableCell>
                                    <TableCell className="font-bold">{formatCurrency(totals.subtotal)}</TableCell>
                                    <TableCell className="font-bold text-amber-600">{formatCurrency(totals.discounts)}</TableCell>
                                    <TableCell className="text-muted-foreground font-bold">{formatCurrency(totals.vat)}</TableCell>
                                    <TableCell className="text-muted-foreground font-bold">{formatCurrency(totals.shipping)}</TableCell>
                                    <TableCell className="font-bold text-rose-600">{formatCurrency(totals.refunds)}</TableCell>
                                    <TableCell className="font-bold text-green-600">{formatCurrency(totals.total)}</TableCell>
                                </TableRow>
                            }
                        />
                    </CardContent>
                </Card>

                {isSuperAdmin && (
                    <BreakdownCard
                        title="المبيعات حسب الفرع"
                        nameHeader="الفرع"
                        rows={byBranch.map((b) => ({ key: b.branchId, name: b.branchName, count: b.count, total: b.total }))}
                    />
                )}

                <BreakdownCard
                    title="المبيعات حسب الموظف"
                    nameHeader="الموظف"
                    rows={byEmployee.map((e) => ({ key: e.userId, name: e.userName, count: e.count, total: e.total }))}
                />

                <PaymentMethodCard rows={byPaymentMethod} invoices={methodInvoices} totals={totals} receiptsUrl={isAuditor ? null : receiptsUrl} settlement={isAuditor ? null : settlement} />

                {/* By day */}
                <Card>
                    <CardHeader>
                        <CardTitle>المبيعات اليومية</CardTitle>
                    </CardHeader>
                    <CardContent className="p-0">
                        <DataTable
                            className="rounded-none bg-transparent shadow-none"
                            columns={dayColumns}
                            data={byDay}
                            keyExtractor={(row) => row.date}
                            emptyState={EMPTY_STATE}
                            footer={
                                <TableRow>
                                    <TableCell />
                                    <TableCell className="font-bold">الإجمالي</TableCell>
                                    <TableCell className="font-bold">{totals.invoiceCount}</TableCell>
                                    <TableCell className="font-bold">{formatCurrency(totals.total)}</TableCell>
                                    <TableCell className="font-bold">{formatCurrency(totals.cash)}</TableCell>
                                    <TableCell className="font-bold text-amber-600">{formatCurrency(totals.expenses)}</TableCell>
                                    <TableCell className="font-bold">
                                        <Remaining value={totals.cashRemaining} />
                                    </TableCell>
                                    <TableCell className="font-bold">
                                        <Remaining value={totals.net} />
                                    </TableCell>
                                </TableRow>
                            }
                        />
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}

function SummaryCard({
    icon,
    label,
    value,
    valueClass,
    hint,
}: {
    icon: React.ReactNode;
    label: string;
    value: string;
    valueClass?: string;
    /** An explanation shown on hovering the card — for a number that is misread without one */
    hint?: string;
}) {
    return (
        <Card className="min-w-0">
            <CardHeader className="pb-2">
                <CardTitle className="text-muted-foreground flex items-center gap-2 text-sm font-medium">
                    <span className="shrink-0">{icon}</span>
                    <span className="truncate">{label}</span>
                    {hint && (
                        <TooltipProvider delayDuration={100}>
                            <Tooltip>
                                <TooltipTrigger asChild>
                                    <span className="shrink-0 cursor-help">
                                        <Info className="size-3.5" aria-hidden />
                                        <span className="sr-only">{hint}</span>
                                    </span>
                                </TooltipTrigger>
                                <TooltipContent className="max-w-xs">{hint}</TooltipContent>
                            </Tooltip>
                        </TooltipProvider>
                    )}
                </CardTitle>
            </CardHeader>
            <CardContent>
                <p className={`truncate text-xl font-bold sm:text-2xl ${valueClass ?? ''}`}>{value}</p>
            </CardContent>
        </Card>
    );
}

/**
 * Task 97 — "sales by payment method" with the expenses and remaining cash columns (and Task 119:
 * transfer expenses and the total after deducting each of them, in the total row). Both numbers are
 * on the cash row alone; if there are several cash rows (a super admin across branches that each
 * have their own method), they are in the total row alone, since it is not known which drawer paid
 * which expense.
 */
function PaymentMethodCard({
    rows,
    invoices,
    totals,
    receiptsUrl,
    settlement,
}: {
    rows: SalesReportPaymentMethodRow[];
    invoices?: Record<number, SalesReportMethodInvoice[]>;
    totals: SalesReportTotals;
    receiptsUrl: ((methodId?: number) => string) | null;
    settlement: SalesReportSettlement | null;
}) {
    const cashRows = rows.filter((r) => r.isCash).length;
    const onRow = (row: SalesReportPaymentMethodRow) => row.isCash && cashRows === 1;
    // Task 234: a transfer expense from a bank account not linked to a payment method — in the
    // total alone.
    const unlinkedTransfer = Math.round((totals.transferExpenses - rows.reduce((sum, r) => sum + r.transferExpenses, 0)) * 100) / 100;
    const columns: ColumnDef<SalesReportPaymentMethodRow>[] = [
        { key: 'name', header: 'طريقة الدفع', className: 'font-medium', cell: (row) => row.methodName },
        { key: 'count', header: 'عدد الفواتير', cell: (row) => row.count },
        // Task 176: the total before subtracting refunds, then refunds, then the net.
        { key: 'gross', header: 'الإجمالي', className: 'font-medium', cell: (row) => formatCurrency(row.total + row.refunds) },
        // Task 131: what was refunded by this method in the period.
        {
            key: 'refunds',
            header: <HintedHeader label="المرتجعات" hint="ما رُدّ للعملاء بهذه الطريقة يوم تنفيذ الاسترجاع." />,
            className: 'text-rose-600',
            cell: (row) => (row.refunds > 0 ? formatCurrency(row.refunds) : '—'),
        },
        { key: 'total', header: 'الصافي', className: 'font-semibold text-green-600', cell: (row) => formatCurrency(row.total) },
        {
            key: 'expenses',
            header: 'مصروفات نقد',
            className: 'text-amber-600',
            cell: (row) => (onRow(row) ? formatCurrency(totals.cashExpenses) : '—'),
        },
        // Task 234: a transfer expense is in its bank account's method row, like a cash expense on
        // the cash row.
        {
            key: 'transferExpenses',
            header: 'مصروفات تحويل',
            className: 'text-amber-600',
            cell: (row) => (row.transferExpenses > 0 ? formatCurrency(row.transferExpenses) : '—'),
        },
        {
            key: 'cashRemaining',
            header: <HintedHeader label="المتبقي من النقد" hint={CASH_HINT} />,
            className: 'font-semibold',
            cell: (row) => (onRow(row) ? <Remaining value={totals.cashRemaining} /> : '—'),
        },
        { key: 'totalAfterCash', header: 'الإجمالي بعد خصم مصروف النقد', cell: () => '—' },
        {
            key: 'totalAfterTransfer',
            header: 'الإجمالي بعد خصم مصروف التحويل',
            className: 'font-semibold',
            cell: (row) => (row.transferExpenses > 0 ? <Remaining value={row.total - row.transferExpenses} /> : '—'),
        },
        {
            key: 'receipts',
            header: <span className="sr-only">الإيصالات</span>,
            cell: (row) =>
                row.methodId !== null &&
                receiptsUrl && (
                    <Button asChild variant="ghost" size="icon" title={`تنزيل إيصالات ${row.methodName}`}>
                        <a href={receiptsUrl(row.methodId)}>
                            <FileArchive className="size-4" />
                        </a>
                    </Button>
                ),
        },
    ];

    return (
        <Card className="mb-6">
            <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-2">
                <CardTitle>المبيعات حسب طريقة الدفع</CardTitle>
                {settlement && <SettlementFile settlement={settlement} />}
            </CardHeader>
            <CardContent className="p-0">
                {cashRows === 0 && totals.cashExpenses > 0 && (
                    <div className="flex items-start gap-2 border-b border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-800 dark:border-amber-900 dark:bg-amber-950/30 dark:text-amber-300">
                        <Info className="mt-0.5 size-4 shrink-0" aria-hidden />
                        <span>لا تحصيل بطريقة دفع معلَّمة «نقدية» في هذه الفترة، فالمصروفات مطروحةٌ من صفر. تُعلَّم طريقة النقد من إعدادات طرق الدفع.</span>
                    </div>
                )}
                {unlinkedTransfer > 0 && (
                    <div className="flex items-start gap-2 border-b border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-800 dark:border-amber-900 dark:bg-amber-950/30 dark:text-amber-300">
                        <Info className="mt-0.5 size-4 shrink-0" aria-hidden />
                        <span>
                            {formatCurrency(unlinkedTransfer)} مصروفات تحويل من حسابات بنكية غير مربوطة بطريقة دفع، فتظهر في الإجمالي وحده. اربط الحساب
                            بطريقته من الإعدادات ← الحسابات البنكية.
                        </span>
                    </div>
                )}
                <DataTable
                    className="rounded-none bg-transparent shadow-none"
                    columns={columns}
                    data={rows}
                    keyExtractor={(row) => row.methodId ?? 0}
                    emptyState={EMPTY_STATE}
                    renderSubRow={(row) => <MethodInvoices rows={invoices?.[row.methodId ?? 0]} />}
                    footer={
                        <TableRow>
                            <TableCell />
                            <TableCell />
                            <TableCell className="font-bold">الإجمالي</TableCell>
                            <TableCell />
                            <TableCell className="font-bold">{formatCurrency(totals.total + totals.refunds)}</TableCell>
                            <TableCell className="font-bold text-rose-600">{totals.refunds > 0 ? formatCurrency(totals.refunds) : '—'}</TableCell>
                            <TableCell className="font-bold text-green-600">{formatCurrency(totals.total)}</TableCell>
                            <TableCell className="font-bold text-amber-600">{formatCurrency(totals.cashExpenses)}</TableCell>
                            <TableCell className="font-bold text-amber-600">{formatCurrency(totals.transferExpenses)}</TableCell>
                            <TableCell className="font-bold">
                                <Remaining value={totals.cashRemaining} />
                            </TableCell>
                            <TableCell className="font-bold">
                                <Remaining value={totals.totalAfterCashExpenses} />
                            </TableCell>
                            <TableCell className="font-bold">
                                <Remaining value={totals.totalAfterTransferExpenses} />
                            </TableCell>
                            <TableCell />
                        </TableRow>
                    }
                />
            </CardContent>
        </Card>
    );
}

const methodInvoiceColumns: ColumnDef<SalesReportMethodInvoice>[] = [
    {
        key: 'invoiceNumber',
        header: 'رقم الفاتورة',
        className: 'font-mono text-xs',
        cell: (r) => (
            <Link href={`/invoices/${r.invoiceType}/${r.invoiceId}`} className="text-primary hover:underline" dir="ltr">
                {r.invoiceNumber}
            </Link>
        ),
    },
    { key: 'kind', header: 'الحركة', cell: (r) => <span className={r.kind === 'مرتجع' ? 'text-rose-600' : undefined}>{r.kind}</span> },
    {
        key: 'invoiceCreatedAt',
        header: 'تاريخ الإنشاء',
        // A day other than the collection day is marked: this is what confuses whoever reviews
        // today's invoices.
        cell: (r) => {
            const created = formatDateNumeric(r.invoiceCreatedAt);
            const differs = r.paidAt !== null && created !== formatDateNumeric(r.paidAt);
            return <span className={differs ? 'font-medium text-amber-600' : 'text-muted-foreground'}>{created}</span>;
        },
    },
    { key: 'paidAt', header: 'تاريخ التحصيل', cell: (r) => (r.paidAt ? formatDateTimeNumeric(r.paidAt) : '—') },
    { key: 'userName', header: 'الموظف', cell: (r) => r.userName },
    { key: 'total', header: 'المبلغ', className: 'font-semibold', cell: (r) => <span className={r.total < 0 ? 'text-rose-600' : undefined}>{formatCurrency(r.total)}</span> },
];

/**
 * Task 178 — the collection events under the payment method. `rows` is deferred: undefined until it
 * arrives.
 */
function MethodInvoices({ rows }: { rows: SalesReportMethodInvoice[] | undefined }) {
    if (rows === undefined) return <p className="text-muted-foreground px-4 py-3 text-sm">جارٍ التحميل…</p>;

    return (
        <DataTable
            className="rounded-none bg-transparent shadow-none"
            columns={methodInvoiceColumns}
            data={rows}
            keyExtractor={(r) => `${r.invoiceType}-${r.invoiceId}-${r.kind}-${r.paidAt}`}
            emptyState={EMPTY_STATE}
        />
    );
}

/**
 * Task 122 — the network balancing file for the report's day and branch: an upload (replacing the
 * previous) and a link to the existing one. Its content is not read.
 */
function SettlementFile({ settlement }: { settlement: SalesReportSettlement }) {
    const input = useRef<HTMLInputElement>(null);
    const upload = (file: File | undefined) => {
        if (!file) return;
        router.post(
            '/reports/sales/settlement-file',
            { branch: settlement.branchId, date: settlement.date, file },
            { forceFormData: true, preserveScroll: true, onFinish: () => input.current && (input.current.value = '') },
        );
    };

    return (
        <div className="flex flex-wrap items-center gap-2 text-sm">
            {settlement.file && (
                <a href={settlement.file.url} target="_blank" rel="noreferrer" className="text-primary inline-flex items-center gap-1 hover:underline">
                    <Paperclip className="size-4" />
                    <span className="max-w-48 truncate">{settlement.file.name}</span>
                </a>
            )}
            <input ref={input} type="file" accept=".pdf,.jpg,.jpeg,.png,.webp,.xlsx,.xls,.csv" hidden onChange={(e) => upload(e.target.files?.[0])} />
            <Button type="button" variant="outline" size="sm" onClick={() => input.current?.click()}>
                <Upload className="size-4" /> {settlement.file ? 'استبدال ملف موازنة الشبكة' : 'رفع ملف موازنة الشبكة'}
            </Button>
        </div>
    );
}

interface BreakdownRow {
    key: number;
    name: string;
    count: number;
    total: number;
}

function BreakdownCard({ title, nameHeader, rows }: { title: string; nameHeader: string; rows: BreakdownRow[] }) {
    const total = rows.reduce((sum, r) => sum + r.total, 0);

    return (
        <Card className="mb-6">
            <CardHeader>
                <CardTitle>{title}</CardTitle>
            </CardHeader>
            <CardContent className="p-0">
                <DataTable
                    className="rounded-none bg-transparent shadow-none"
                    columns={breakdownColumns(nameHeader)}
                    data={rows}
                    keyExtractor={(row) => row.key}
                    emptyState={EMPTY_STATE}
                    footer={
                        <TableRow>
                            <TableCell />
                            <TableCell className="font-bold">الإجمالي</TableCell>
                            <TableCell />
                            <TableCell className="font-bold text-green-600">{formatCurrency(total)}</TableCell>
                        </TableRow>
                    }
                />
            </CardContent>
        </Card>
    );
}
