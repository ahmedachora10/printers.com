import PaymentFormModal from '@/components/agent-payments/payment-form-modal';
import { DataTable, TablePagination, type ColumnDef } from '@/components/data-table';
import DateRangeBar from '@/components/reports/date-range-bar';
import { FilterMultiSelect, type FilterOption } from '@/components/reports/filter-fields';
import SortHeader from '@/components/reports/sort-header';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useReportFilters, type FilterValues } from '@/hooks/use-report-filters';
import AppLayout from '@/layouts/app-layout';
import { formatCurrency } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { type AgentOutstanding, type AgentPaymentRow, type PaginatedAgentPayment } from '@/types/agent-payment';
import { router } from '@inertiajs/react';
import { Receipt, Wallet, X } from 'lucide-react';
import { useMemo, useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'مدفوعات المناديب', href: '/agent-payments' }];

const PAGE_URL = '/agent-payments';

/** "15/08" from YYYY-MM-DD — day/month are enough to describe the range above the card. */
function shortDate(iso: string): string {
    const [, month, day] = iso.split('-');

    return `${day}/${month}`;
}

/**
 * The applied range's description; without a range it says "all periods" explicitly so the number
 * is not read as today's.
 */
function rangeLabel(from: string, to: string): string {
    if (!from && !to) return 'كل الفترات';
    if (from && to) return `${shortDate(from)} — ${shortDate(to)}`;

    return from ? `من ${shortDate(from)}` : `حتى ${shortDate(to)}`;
}

interface Props {
    agents: AgentOutstanding[];
    /**
     * All the agents in the card's scope before filtering by due_agents — for the card's filter and
     * the log's filter.
     */
    agentOptions: FilterOption[];
    payments: PaginatedAgentPayment;
    /** The totals of the **applied range**, not the displayed page. */
    paymentTotals: { paymentsCount: number; paidTotal: number };
    filters: {
        from?: string | null;
        to?: string | null;
        agent?: string | null;
        sort: string;
        dir: 'asc' | 'desc';
        /** Task 232: the filters of the due commissions card alone. */
        due_from?: string | null;
        due_to?: string | null;
        /** Task 245: two lists "3,7" (empty = all). */
        due_branch?: string | null;
        due_agents?: string | null;
        due_sort?: string | null;
    };
    /** For the super admin alone. */
    branches: { id: number; name: string }[] | null;
}

export default function AgentPaymentsIndex({ agents, agentOptions, payments, paymentTotals, filters, branches }: Props) {
    const [payingKey, setPayingKey] = useState<string | null>(null);
    // The row is read from the live props: changing the period inside the dialog reloads what is
    // due.
    const paying = agents.find((a) => `${a.id}-${a.branchId}` === payingKey) ?? null;

    const applied: FilterValues = {
        from: filters.from ?? '',
        to: filters.to ?? '',
        agent: filters.agent ?? '',
        sort: filters.sort,
        dir: filters.dir,
        due_from: filters.due_from ?? '',
        due_to: filters.due_to ?? '',
        due_branch: filters.due_branch ?? '',
        due_agents: filters.due_agents ?? '',
        due_sort: filters.due_sort ?? 'name',
    };

    // The default sort (paid_at descending) is not written in the link — otherwise every navigation
    // would carry two parameters that change nothing. The card's filters (due_*) are in the same
    // hook so that navigating with the log's filters does not drop them, and vice versa.
    const f = useReportFilters(PAGE_URL, applied, {
        from: '',
        to: '',
        agent: '',
        sort: 'paid_at',
        dir: 'desc',
        due_from: '',
        due_to: '',
        due_branch: '',
        due_agents: '',
        due_sort: 'name',
    });

    // A reversed range is refused by the server — wait until it is put right.
    const setDueRange = (from: string, to: string) => {
        if (!from || !to || from <= to) f.replaceMany({ due_from: from, due_to: to });
    };
    const hasDueFilter = !!applied.due_from || !!applied.due_to || !!applied.due_branch || !!applied.due_agents || applied.due_sort !== 'name';

    // The first click on a column sorts it descending (newest/largest first), and the second flips
    // it.
    const handleSort = (key: string) =>
        f.replaceMany({ sort: key, dir: applied.sort === key && applied.dir === 'desc' ? 'asc' : 'desc' });

    const hasRange = !!applied.from || !!applied.to;

    const totalOutstanding = useMemo(
        () => agents.reduce((sum, a) => sum + a.outstandingRebate, 0),
        [agents],
    );

    const columns = useMemo<ColumnDef<AgentPaymentRow>[]>(
        () => [
            { key: 'agent', header: 'المندوب', cell: (p) => <span className="font-medium">{p.agentName ?? '—'}</span> },
            { key: 'branch', header: 'الفرع', cell: (p) => p.branchName ?? '—' },
            {
                key: 'period',
                header: 'الفترة',
                cell: (p) => (
                    <span className="whitespace-nowrap tabular-nums" dir="ltr">
                        {p.periodStart} — {p.periodEnd}
                    </span>
                ),
            },
            {
                key: 'invoices',
                header: <SortHeader label="الفواتير" sortKey="total_invoices" sort={applied.sort} dir={applied.dir as 'asc' | 'desc'} onSort={handleSort} />,
                cell: (p) => <span className="tabular-nums">{p.totalInvoices}</span>,
            },
            {
                key: 'rebate',
                header: <SortHeader label="الإجمالي" sortKey="total_rebate" sort={applied.sort} dir={applied.dir as 'asc' | 'desc'} onSort={handleSort} />,
                cell: (p) => <span className="font-semibold tabular-nums">{formatCurrency(p.totalRebate)}</span>,
            },
            { key: 'paidBy', header: 'بواسطة', cell: (p) => p.paidBy ?? '—' },
            {
                key: 'paidAt',
                header: <SortHeader label="التاريخ" sortKey="paid_at" sort={applied.sort} dir={applied.dir as 'asc' | 'desc'} onSort={handleSort} />,
                cell: (p) => (
                    <span className="tabular-nums" dir="ltr">
                        {p.paidAt}
                    </span>
                ),
            },
        ],
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [applied.sort, applied.dir],
    );

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="p-6">
                <div className="mb-6 flex items-center justify-between">
                    <h1 className="text-2xl font-bold">مدفوعات المناديب</h1>
                    <div className="rounded-lg border bg-muted/40 px-4 py-2 text-sm">
                        <span className="text-muted-foreground">إجمالي العمولات المستحقة: </span>
                        <span className="font-bold tabular-nums">{formatCurrency(totalOutstanding)}</span>
                    </div>
                </div>

                {/* Outstanding rebate per agent */}
                <Card className="mb-6">
                    <CardHeader className="pb-3">
                        <CardTitle className="text-base">العمولات المستحقة</CardTitle>
                        <p className="text-muted-foreground text-xs">
                            {applied.due_from || applied.due_to
                                ? `المستحق ${rangeLabel(applied.due_from, applied.due_to)} — ما استُحقّ في هذه الفترة ولم يُصرف.`
                                : 'رصيد قائم منذ آخر تسوية — لا يتأثر بالمدى التاريخي المطبَّق على سجل الدفعات.'}
                        </p>
                        {/* Task 232: the card's filters alone. */}
                        <div className="flex flex-wrap items-center gap-2 pt-2">
                            <Input
                                type="date"
                                aria-label="المستحق من تاريخ"
                                className="h-9 w-auto sm:h-8"
                                dir="ltr"
                                value={applied.due_from}
                                onChange={(e) => setDueRange(e.target.value, applied.due_to)}
                            />
                            <Input
                                type="date"
                                aria-label="المستحق إلى تاريخ"
                                className="h-9 w-auto sm:h-8"
                                dir="ltr"
                                value={applied.due_to}
                                onChange={(e) => setDueRange(applied.due_from, e.target.value)}
                            />
                            {branches && (
                                <FilterMultiSelect
                                    collapsible
                                    className="w-full sm:w-56"
                                    value={applied.due_branch}
                                    onChange={(v) => f.replace('due_branch', v)}
                                    options={branches.map((b) => ({ value: b.id.toString(), label: b.name }))}
                                    allLabel="كل الفروع"
                                    searchPlaceholder="ابحث عن فرع..."
                                />
                            )}
                            <FilterMultiSelect
                                collapsible
                                className="w-full sm:w-56"
                                value={applied.due_agents}
                                onChange={(v) => f.replace('due_agents', v)}
                                options={agentOptions}
                                allLabel="كل المناديب"
                                searchPlaceholder="ابحث باسم المندوب..."
                            />
                            <Select value={applied.due_sort} onValueChange={(v) => f.replace('due_sort', v)}>
                                <SelectTrigger className="h-9 w-auto min-w-36 sm:h-8">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="name">ترتيب: الاسم</SelectItem>
                                    <SelectItem value="amount">ترتيب: الأعلى مستحقاً</SelectItem>
                                </SelectContent>
                            </Select>
                            {hasDueFilter && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    onClick={() => f.replaceMany({ due_from: '', due_to: '', due_branch: '', due_agents: '', due_sort: 'name' })}
                                >
                                    <X className="size-3" /> مسح
                                </Button>
                            )}
                        </div>
                    </CardHeader>
                    <CardContent>
                        {agents.length === 0 ? (
                            <p className="text-muted-foreground text-sm">لا يوجد مناديب.</p>
                        ) : (
                            <div className="divide-y">
                                {agents.map((a) => (
                                    <div key={`${a.id}-${a.branchId}`} className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 py-3">
                                        <div className="flex min-w-0 flex-wrap items-center gap-2">
                                            <span className="font-medium">{a.name}</span>
                                            {/* Each branch of a multi-branch agent is settled on its own row. */}
                                            <Badge variant="secondary">{a.branchName}</Badge>
                                            {!a.isActive && (
                                                <Badge variant="outline" className="text-muted-foreground">
                                                    غير نشط
                                                </Badge>
                                            )}
                                        </div>
                                        <div className="flex items-center gap-4">
                                            <div className="text-left">
                                                <span className="font-semibold tabular-nums">
                                                    {formatCurrency(a.outstandingRebate)}
                                                </span>
                                                <span className="text-muted-foreground mr-2 text-xs">
                                                    ({a.outstandingInvoices} فاتورة)
                                                </span>
                                            </div>
                                            <Button
                                                size="sm"
                                                disabled={a.outstandingRebate <= 0}
                                                onClick={() => setPayingKey(`${a.id}-${a.branchId}`)}
                                            >
                                                <Wallet className="size-4" /> دفع
                                            </Button>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </CardContent>
                </Card>

                {/* Payment history — the only half the date range applies to. */}
                <h2 className="mb-3 text-lg font-semibold">سجل الدفعات</h2>

                <Card className="mb-3 flex flex-wrap items-center justify-between gap-x-4 gap-y-3 rounded-md px-4 py-3.5 sm:px-5">
                    <DateRangeBar filters={f} from={applied.from} to={applied.to} />
                    <div className="flex flex-1 flex-wrap items-center justify-end gap-2">
                        <Select value={applied.agent || 'all'} onValueChange={(v) => f.replace('agent', v === 'all' ? '' : v)}>
                            <SelectTrigger className="h-9 min-w-0 flex-1 sm:h-8 sm:max-w-64">
                                <SelectValue placeholder="كل المناديب" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">كل المناديب</SelectItem>
                                {agentOptions.map((o) => (
                                    <SelectItem key={o.value} value={o.value}>
                                        {o.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {/* A type="date" field cannot be emptied by typing, so clearing needs a button. */}
                        {(hasRange || applied.agent) && (
                            <Button type="button" variant="ghost" size="sm" onClick={() => f.replaceMany({ from: '', to: '', agent: '' })}>
                                <X className="size-3" /> مسح التصفية
                            </Button>
                        )}
                    </div>
                </Card>

                <div className="mb-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <SummaryTile
                        icon={<Receipt className="size-4" />}
                        label="عدد الدفعات"
                        value={paymentTotals.paymentsCount.toLocaleString('en-US')}
                        hint={rangeLabel(applied.from, applied.to)}
                    />
                    <SummaryTile
                        icon={<Wallet className="size-4" />}
                        label="إجمالي المدفوع"
                        value={formatCurrency(paymentTotals.paidTotal)}
                        hint={rangeLabel(applied.from, applied.to)}
                    />
                </div>

                <DataTable rowOffset={Number(payments.meta.from ?? 1) - 1} columns={columns} data={payments.data} keyExtractor={(p) => p.id} />
                <TablePagination
                    currentPage={payments.meta.current_page as number}
                    totalPages={payments.meta.last_page as number}
                    totalItems={payments.meta.total as number}
                    from={payments.meta.from as number}
                    to={payments.meta.to as number}
                    // router.reload keeps the link's current parameters, so the range and sort are
                    // not lost when the page changes.
                    onPageChange={(page) => router.reload({ data: { page } })}
                />
            </div>

            <PaymentFormModal
                key={payingKey ?? 'none'}
                open={!!paying}
                onOpenChange={(open) => !open && setPayingKey(null)}
                agent={paying}
                dueFrom={applied.due_from}
                dueTo={applied.due_to}
                onPeriodChange={setDueRange}
            />
        </AppLayout>
    );
}

function SummaryTile({ icon, label, value, hint }: { icon: React.ReactNode; label: string; value: string; hint: string }) {
    return (
        <Card className="px-4 py-3">
            <div className="text-muted-foreground flex items-center gap-2 text-sm font-medium">
                {icon} {label}
            </div>
            <p className="text-2xl font-bold tabular-nums">{value}</p>
            <p className="text-muted-foreground text-xs">{hint}</p>
        </Card>
    );
}
