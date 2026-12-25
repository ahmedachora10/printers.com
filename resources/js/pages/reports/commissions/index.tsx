import { AmountSortSelect, sortByAmount, type AmountSort } from '@/components/commissions/amount-sort-select';
import { DataTable, type ColumnDef } from '@/components/data-table';
import { ReportExportButton } from '@/components/report-export-button';
import { ActiveFilterChips, namesOf, type FilterChip } from '@/components/reports/active-filter-chips';
import DateRangeBar from '@/components/reports/date-range-bar';
import { FilterMultiSelect, FilterSelect } from '@/components/reports/filter-fields';
import { FilterModal } from '@/components/reports/filter-modal';
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { TableCell, TableRow } from '@/components/ui/table';
import { useReportFilters, type FilterValues } from '@/hooks/use-report-filters';
import AppLayout from '@/layouts/app-layout';
import { formatCurrency, formatDate } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import {
    type CommissionReportDayRow,
    type CommissionReportFilters,
    type CommissionReportLine,
    type CommissionReportSummaryRow,
    type CommissionReportTotals,
} from '@/types/report';
import { Link } from '@inertiajs/react';
import { Banknote, Coins, Handshake, Package, Receipt, TrendingUp, Wallet } from 'lucide-react';
import { useMemo, useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'تقرير العمولات', href: '/reports/commissions' }];

const STATUS_LABELS: Record<string, string> = { pending: 'معلقة', paid: 'مصروفة', returned: 'مرتجعة' };

interface Props {
    summary: CommissionReportSummaryRow[];
    byDay: CommissionReportDayRow[];
    lines: CommissionReportLine[];
    totals: CommissionReportTotals;
    filters: CommissionReportFilters;
    /** Today — the date fields' cleared value, since the report opens on today. */
    defaultDate: string;
    employees: { id: number; name: string }[];
    branches: { id: number; name: string }[];
    isSuperAdmin: boolean;
    isEmployee: boolean;
}

const dayColumns: ColumnDef<CommissionReportDayRow>[] = [
    { key: 'date', header: 'التاريخ', className: 'font-medium', cell: (row) => formatDate(row.date) },
    { key: 'invoiceCount', header: 'عدد الفواتير', cell: (row) => row.invoiceCount },
    { key: 'lineCount', header: 'عدد البنود', cell: (row) => row.lineCount },
    { key: 'revenue', header: 'الإجمالي', className: 'font-semibold', cell: (row) => formatCurrency(row.revenue) },
    { key: 'collected', header: 'المحصّل', className: 'text-blue-600', cell: (row) => formatCurrency(row.collected) },
    { key: 'vat', header: 'الضريبة', className: 'text-muted-foreground', cell: (row) => formatCurrency(row.vat) },
    { key: 'earned', header: 'عمولات الموظفين', cell: (row) => formatCurrency(row.earned) },
    { key: 'lineCommission', header: 'عمولات خارجية', className: 'text-sky-600', cell: (row) => formatCurrency(row.lineCommission) },
    { key: 'materials', header: 'تكلفة الخامات', className: 'text-muted-foreground', cell: (row) => formatCurrency(row.materials) },
    {
        key: 'afterMaterials',
        header: <span title="الإجمالي − تكلفة الخامات − العمولات الخارجية">الإجمالي بعد تكلفة الخامات</span>,
        className: 'font-semibold',
        cell: (row) => formatCurrency(row.afterMaterials),
    },
    { key: 'paid', header: 'المصروف', className: 'text-green-600', cell: (row) => formatCurrency(row.paid) },
    { key: 'pending', header: 'المستحق', className: 'text-amber-600', cell: (row) => formatCurrency(row.pending) },
];

const REPORT_URL = '/reports/commissions';

const summaryColumns: ColumnDef<CommissionReportSummaryRow>[] = [
    { key: 'userName', header: 'الموظف', className: 'font-medium', cell: (row) => row.userName },
    { key: 'lineCount', header: 'عدد البنود', cell: (row) => row.lineCount },
    { key: 'revenue', header: 'الإجمالي', className: 'font-semibold', cell: (row) => formatCurrency(row.revenue) },
    { key: 'collected', header: 'المحصّل', className: 'text-blue-600', cell: (row) => formatCurrency(row.collected) },
    { key: 'serviceEarned', header: 'عمولات الخدمات', className: 'text-muted-foreground', cell: (row) => formatCurrency(row.serviceEarned) },
    { key: 'productEarned', header: 'عمولات المنتجات', className: 'text-muted-foreground', cell: (row) => formatCurrency(row.productEarned) },
    { key: 'earned', header: 'عمولات الموظفين', cell: (row) => formatCurrency(row.earned) },
    { key: 'lineCommission', header: 'عمولات خارجية', className: 'text-sky-600', cell: (row) => formatCurrency(row.lineCommission) },
    { key: 'materials', header: 'تكلفة الخامات', className: 'text-muted-foreground', cell: (row) => formatCurrency(row.materials) },
    { key: 'paid', header: 'المصروف', className: 'text-green-600', cell: (row) => formatCurrency(row.paid) },
    {
        key: 'pending',
        header: 'المستحق',
        cell: (row) =>
            row.pending > 0 ? (
                <span className="font-semibold text-amber-600">{formatCurrency(row.pending)}</span>
            ) : (
                <span className="text-muted-foreground">—</span>
            ),
    },
];

const detailColumns: ColumnDef<CommissionReportLine>[] = [
    {
        key: 'invoiceNumber',
        header: 'رقم الفاتورة',
        className: 'font-mono text-xs',
        cell: (line) => (
            <Link href={`/invoices/service/${line.invoiceId}`} className="text-primary hover:underline" dir="ltr">
                {line.invoiceNumber}
            </Link>
        ),
    },
    {
        key: 'serviceName',
        header: 'الخدمة',
        cell: (line) => (
            <>
                {line.serviceName}
                {line.isProduct && (
                    <Badge variant="outline" className="ms-1.5 text-[10px]">
                        منتج
                    </Badge>
                )}
            </>
        ),
    },
    { key: 'sourceLabel', header: 'المصدر', className: 'text-sm text-muted-foreground', cell: (line) => line.sourceLabel },
    { key: 'tierApplied', header: 'الشريحة', cell: (line) => line.tierApplied ?? '—' },
    { key: 'invoiceTotal', header: 'إجمالي الفاتورة', className: 'text-muted-foreground', cell: (line) => formatCurrency(line.invoiceTotal) },
    { key: 'invoiceCollected', header: 'المحصّل', className: 'text-blue-600', cell: (line) => formatCurrency(line.invoiceCollected) },
    { key: 'amount', header: 'عمولة الموظف', className: 'font-semibold', cell: (line) => formatCurrency(line.amount) },
    {
        key: 'lineCommission',
        header: 'عمولات خارجية',
        className: 'text-sky-600',
        cell: (line) => (line.lineCommission > 0 ? formatCurrency(line.lineCommission) : <span className="text-muted-foreground">—</span>),
    },
    {
        key: 'materials',
        header: 'تكلفة الخامات',
        className: 'text-muted-foreground',
        cell: (line) => (line.materials > 0 ? formatCurrency(line.materials) : <span className="text-muted-foreground">—</span>),
    },
    {
        key: 'status',
        header: 'الحالة',
        cell: (line) => <InvoiceStatusBadge status={line.invoiceStatus} />,
    },
    { key: 'earnedAt', header: 'تاريخ الاستحقاق', className: 'text-sm', cell: (line) => (line.earnedAt ? formatDate(line.earnedAt) : '—') },
];

export default function CommissionReportIndex({
    summary,
    byDay,
    lines,
    totals,
    filters,
    defaultDate,
    employees,
    branches,
    isSuperAdmin,
    isEmployee,
}: Props) {
    const canPickEmployee = employees.length > 0;
    const canPickBranch = isSuperAdmin && branches.length > 0;

    // Today is the cleared state of the date fields, so an untouched report shows
    // no date chips and clearing one snaps that end back to today.
    const defaults = useMemo<FilterValues>(() => ({ from: defaultDate, to: defaultDate, employee: '', branch: '', status: 'all' }), [defaultDate]);

    const applied: FilterValues = {
        from: filters.from ?? defaultDate,
        to: filters.to ?? defaultDate,
        employee: filters.employee ?? '',
        branch: filters.branch ?? '',
        status: filters.status ?? 'all',
    };
    const f = useReportFilters(REPORT_URL, applied, defaults);

    const qs = new URLSearchParams(f.appliedQuery).toString();
    const exportUrl = `${REPORT_URL}/export${qs ? `?${qs}` : ''}`;

    // No chips for from/to — the range is always visible in the bar above.
    const chips: FilterChip[] = [];
    if (f.isActive('branch')) {
        chips.push({ key: 'branch', label: `الفرع: ${namesOf(branches, applied.branch)}`, onRemove: () => f.remove('branch') });
    }
    if (f.isActive('employee')) {
        chips.push({ key: 'employee', label: `الموظف: ${namesOf(employees, applied.employee)}`, onRemove: () => f.remove('employee') });
    }
    if (f.isActive('status')) {
        chips.push({ key: 'status', label: `الحالة: ${STATUS_LABELS[applied.status] ?? applied.status}`, onRemove: () => f.remove('status') });
    }

    const [sort, setSort] = useState<AmountSort>('name');
    const sortedSummary = useMemo(() => sortByAmount(summary, sort, (row) => row.earned), [summary, sort]);

    const linesByUser = useMemo(() => {
        const map = new Map<number, CommissionReportLine[]>();
        for (const line of lines) {
            const list = map.get(line.userId) ?? [];
            list.push(line);
            map.set(line.userId, list);
        }
        return map;
    }, [lines]);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="p-4 md:p-6">
                <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
                    <h1 className="text-xl font-bold md:text-2xl">تقرير العمولات</h1>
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
                                    collapsible
                                />
                            )}
                            {canPickEmployee && (
                                <FilterMultiSelect
                                    label="الموظف"
                                    value={f.draft.employee}
                                    onChange={(v) => f.setField('employee', v)}
                                    allLabel="كل الموظفين"
                                    searchPlaceholder="ابحث عن موظف..."
                                    options={employees.map((e) => ({ value: e.id.toString(), label: e.name }))}
                                    collapsible
                                />
                            )}
                            <FilterSelect
                                label="الحالة"
                                value={f.draft.status}
                                onChange={(v) => f.setField('status', v)}
                                options={[
                                    { value: 'pending', label: 'معلقة' },
                                    { value: 'paid', label: 'مصروفة' },
                                    { value: 'returned', label: 'مرتجعة' },
                                ]}
                            />
                        </FilterModal>
                        <ReportExportButton href={exportUrl} disabled={totals.lineCount === 0} />
                    </div>
                </div>

                <div className="mb-6">
                    <DateRangeBar filters={f} from={applied.from} to={applied.to} />
                </div>

                <ActiveFilterChips chips={chips} />

                {/* Summary cards */}
                {/* Seven cards: four tracks at xl, all seven only on very wide
                    screens — narrower tracks let the currency figures overflow. */}
                <div className="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 2xl:grid-cols-7">
                    {/* Task 211: the employee sees what they collected, not the administrative revenue. */}
                    {isEmployee ? (
                        <SummaryCard
                            icon={<Coins className="size-4" />}
                            label="المحصّل"
                            value={formatCurrency(totals.collected)}
                            valueClass="text-blue-600"
                        />
                    ) : (
                        <SummaryCard
                            icon={<Coins className="size-4" />}
                            label="إجمالي الإيرادات"
                            hint="الإجمالي − تكلفة الخامات − عمولات الموظفين − العمولات الخارجية"
                            value={formatCurrency(totals.netRevenue)}
                        />
                    )}
                    <SummaryCard
                        icon={<Receipt className="size-4" />}
                        label="إجمالي الضريبة"
                        value={formatCurrency(totals.vat)}
                        valueClass="text-muted-foreground"
                    />
                    <SummaryCard icon={<TrendingUp className="size-4" />} label="عمولات الموظفين" value={formatCurrency(totals.earned)} />
                    <SummaryCard
                        icon={<Banknote className="size-4" />}
                        label="المصروف"
                        value={formatCurrency(totals.paid)}
                        valueClass="text-green-600"
                    />
                    <SummaryCard
                        icon={<Wallet className="size-4" />}
                        label="المستحق"
                        value={formatCurrency(totals.pending)}
                        valueClass="text-amber-600"
                    />
                    <SummaryCard
                        icon={<Handshake className="size-4" />}
                        label="عمولات خارجية"
                        value={formatCurrency(totals.lineCommission)}
                        valueClass="text-sky-600"
                    />
                    {/* The materials cost deducted from the commission base — entirely internal */}
                    <SummaryCard
                        icon={<Package className="size-4" />}
                        label="تكلفة الخامات"
                        value={formatCurrency(totals.materials)}
                        valueClass="text-muted-foreground"
                    />
                </div>

                {/* Per-day breakdown — every day of the range, quiet ones included */}
                <Card className="mb-6">
                    <CardHeader>
                        <CardTitle>العمولات حسب اليوم</CardTitle>
                    </CardHeader>
                    <CardContent className="p-0">
                        <DataTable
                            className="rounded-none bg-transparent shadow-none"
                            columns={dayColumns}
                            data={byDay}
                            keyExtractor={(row) => row.date}
                            emptyState={<span className="text-muted-foreground">لا توجد أيام ضمن الفترة المحددة</span>}
                            footer={
                                <TableRow>
                                    <TableCell />
                                    <TableCell className="font-bold">الإجمالي</TableCell>
                                    <TableCell className="font-bold">{totals.invoiceCount}</TableCell>
                                    <TableCell className="font-bold">{totals.lineCount}</TableCell>
                                    <TableCell className="font-bold">{formatCurrency(totals.revenue)}</TableCell>
                                    <TableCell className="font-bold text-blue-600">{formatCurrency(totals.collected)}</TableCell>
                                    <TableCell className="text-muted-foreground font-bold">{formatCurrency(totals.vat)}</TableCell>
                                    <TableCell className="font-bold">{formatCurrency(totals.earned)}</TableCell>
                                    <TableCell className="font-bold text-sky-600">{formatCurrency(totals.lineCommission)}</TableCell>
                                    <TableCell className="text-muted-foreground font-bold">{formatCurrency(totals.materials)}</TableCell>
                                    <TableCell className="font-bold">{formatCurrency(totals.afterMaterials)}</TableCell>
                                    <TableCell className="font-bold text-green-600">{formatCurrency(totals.paid)}</TableCell>
                                    <TableCell className="font-bold text-amber-600">{formatCurrency(totals.pending)}</TableCell>
                                </TableRow>
                            }
                        />
                    </CardContent>
                </Card>

                {/* Summary table with drill-down */}
                <Card>
                    <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-2 space-y-0">
                        <CardTitle>العمولات حسب الموظف</CardTitle>
                        <AmountSortSelect value={sort} onChange={setSort} />
                    </CardHeader>
                    <CardContent className="p-0">
                        <DataTable
                            className="rounded-none bg-transparent shadow-none"
                            columns={summaryColumns}
                            data={sortedSummary}
                            keyExtractor={(row) => row.userId}
                            emptyState={<span className="text-muted-foreground">لا توجد عمولات مطابقة للتصفية</span>}
                            renderSubRow={(row) => <DetailLines lines={linesByUser.get(row.userId) ?? []} />}
                            footer={
                                <TableRow>
                                    <TableCell />
                                    <TableCell />
                                    <TableCell className="font-bold">الإجمالي</TableCell>
                                    <TableCell className="font-bold">{totals.lineCount}</TableCell>
                                    <TableCell className="font-bold">{formatCurrency(totals.revenue)}</TableCell>
                                    <TableCell className="font-bold text-blue-600">{formatCurrency(totals.collected)}</TableCell>
                                    <TableCell className="text-muted-foreground font-bold">{formatCurrency(totals.serviceEarned)}</TableCell>
                                    <TableCell className="text-muted-foreground font-bold">{formatCurrency(totals.productEarned)}</TableCell>
                                    <TableCell className="font-bold">{formatCurrency(totals.earned)}</TableCell>
                                    <TableCell className="font-bold text-sky-600">{formatCurrency(totals.lineCommission)}</TableCell>
                                    <TableCell className="text-muted-foreground font-bold">{formatCurrency(totals.materials)}</TableCell>
                                    <TableCell className="font-bold text-green-600">{formatCurrency(totals.paid)}</TableCell>
                                    <TableCell className="font-bold text-amber-600">{formatCurrency(totals.pending)}</TableCell>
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
    hint?: string;
}) {
    return (
        <Card className="min-w-0" title={hint}>
            <CardHeader className="pb-2">
                <CardTitle className="text-muted-foreground flex items-center gap-2 text-sm font-medium">
                    <span className="shrink-0">{icon}</span>
                    <span className="truncate">{label}</span>
                </CardTitle>
            </CardHeader>
            <CardContent>
                <p className={`truncate text-xl font-bold sm:text-2xl ${valueClass ?? ''}`}>{value}</p>
            </CardContent>
        </Card>
    );
}

function InvoiceStatusBadge({ status }: { status: CommissionReportLine['invoiceStatus'] }) {
    if (status === 'cancelled') {
        return <Badge variant="destructive">ملغاة</Badge>;
    }
    // A returned invoice keeps its rows on show, but they no longer count towards
    // the totals above — the badge is what says so.
    if (status === 'returned') {
        return <Badge variant="destructive">مرتجعة</Badge>;
    }
    if (status === 'due') {
        return (
            <Badge variant="outline" className="text-amber-600">
                غير مسددة
            </Badge>
        );
    }
    return <Badge className="bg-green-600">معتمدة</Badge>;
}

function DetailLines({ lines }: { lines: CommissionReportLine[] }) {
    return (
        <DataTable
            className="rounded-none border-0 bg-transparent shadow-none"
            columns={detailColumns}
            data={lines}
            keyExtractor={(line) => line.id}
            emptyState={<span className="text-muted-foreground p-4 text-sm">لا توجد بنود.</span>}
        />
    );
}
