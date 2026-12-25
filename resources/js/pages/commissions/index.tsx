import { AmountSortSelect, sortByAmount, type AmountSort } from '@/components/commissions/amount-sort-select';
import CommissionPayModal from '@/components/commissions/commission-pay-modal';
import { DataTable, TablePagination, type ColumnDef } from '@/components/data-table';
import { DateRangeFields, FilterMultiSelect, FilterSelect, type FilterOption } from '@/components/reports/filter-fields';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import AppLayout from '@/layouts/app-layout';
import { formatCurrency, formatDate, todayIso } from '@/lib/utils';
import commissions from '@/routes/commissions';
import { type BreadcrumbItem } from '@/types';
import { type CommissionEmployeeRow, type CommissionPayment, type CommissionSummary, type PaginatedCommissionPayment } from '@/types/commission';
import { router } from '@inertiajs/react';
import { Banknote, ChevronDown, ChevronLeft, ChevronRight, Coins, TrendingUp, Wallet, WalletCards } from 'lucide-react';
import { useMemo, useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'العمولات', href: '/commissions' }];

/** Task 255: YYYY-MM shifted by a number of months. */
function shiftMonth(month: string, by: number): string {
    const [year, m] = month.split('-').map(Number);
    const date = new Date(year, m - 1 + by, 1);
    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}`;
}

/** The number of months in the range, both ends included. */
function monthCount(from: string, to: string): number {
    const [fy, fm] = from.split('-').map(Number);
    const [ty, tm] = to.split('-').map(Number);
    return (ty - fy) * 12 + (tm - fm) + 1;
}

interface Props {
    employees: CommissionEmployeeRow[];
    summary: CommissionSummary;
    payments: PaginatedCommissionPayment;
    branches: { id: number; name: string }[];
    isSuperAdmin: boolean;
    paymentEmployees: FilterOption[];
    filters: { branch?: string; monthFrom: string; monthTo: string; paymentsUser?: string; paymentsFrom?: string; paymentsTo?: string };
}

export default function CommissionsIndex({ employees, summary, payments, branches, isSuperAdmin, paymentEmployees, filters }: Props) {
    const [paying, setPaying] = useState<CommissionEmployeeRow | null>(null);
    const [payOpen, setPayOpen] = useState(false);
    const [sort, setSort] = useState<AmountSort>('name');
    const branchCount = filters.branch ? filters.branch.split(',').length : 0;
    const sortedEmployees = useMemo(() => sortByAmount(employees, sort, (e) => e.totalEarned), [employees, sort]);
    const months = monthCount(filters.monthFrom, filters.monthTo);
    const currentMonth = todayIso().slice(0, 7);

    function openPay(employee: CommissionEmployeeRow) {
        setPaying(employee);
        setPayOpen(true);
    }

    // Every filter rides along so changing one keeps the others; the page resets to 1.
    function applyFilters(next: Partial<Props['filters']>) {
        const { branch, monthFrom, monthTo, paymentsUser, paymentsFrom, paymentsTo } = { ...filters, ...next };
        const keep = (value?: string) => (value && value !== 'all' ? value : undefined);
        router.get(
            commissions.index().url,
            {
                branch: keep(branch),
                month_from: monthFrom,
                month_to: monthTo,
                payments_user: keep(paymentsUser),
                payments_from: keep(paymentsFrom),
                payments_to: keep(paymentsTo),
            },
            { preserveState: true, replace: true },
        );
    }

    // Task 255: the arrow shifts the range by its length, and "next" does not go past the current
    // month.
    function stepRange(dir: -1 | 1) {
        let to = shiftMonth(filters.monthTo, dir * months);
        if (to > currentMonth) {
            to = currentMonth;
        }
        applyFilters({ monthFrom: shiftMonth(to, 1 - months), monthTo: to });
    }

    const employeeColumns = useMemo<ColumnDef<CommissionEmployeeRow>[]>(
        () => [
            {
                key: 'userName',
                header: 'الموظف',
                cell: (item) => <span className="font-medium">{item.userName}</span>,
            },
            {
                key: 'salary',
                // Task 257: the sum of each month's salary in the range, as it was in that month.
                header: months > 1 ? `الراتب (${months} أشهر)` : 'الراتب',
                cell: (item) => formatCurrency(item.salary),
            },
            {
                key: 'totalEarned',
                header: 'إجمالي العمولة',
                cell: (item) => formatCurrency(item.totalEarned),
            },
            {
                key: 'incentives',
                header: 'الحوافز',
                cell: (item) => <span className="text-green-600">{formatCurrency(item.incentives)}</span>,
            },
            {
                key: 'deductions',
                header: 'الحسومات',
                cell: (item) =>
                    item.deductions > 0 ? (
                        <span className="text-red-600" dir="ltr">
                            -{formatCurrency(item.deductions)}
                        </span>
                    ) : (
                        <span className="text-muted-foreground">—</span>
                    ),
            },
            {
                key: 'totalPaid',
                header: 'المصروف',
                cell: (item) => <span className="text-green-600">{formatCurrency(item.totalPaid)}</span>,
            },
            {
                key: 'pending',
                header: 'المستحق',
                cell: (item) =>
                    item.pending > 0 ? (
                        <span className="font-semibold text-amber-600">{formatCurrency(item.pending)}</span>
                    ) : (
                        <span className="text-muted-foreground">—</span>
                    ),
            },
            {
                key: 'netTotal',
                header: 'إجمالي الراتب + العمولة + الحوافز − الحسومات',
                cell: (item) => <span className="font-semibold">{formatCurrency(item.netTotal)}</span>,
            },
            {
                key: 'actions',
                header: '',
                headerClassName: 'w-28',
                cell: (item) => (
                    <Button size="sm" disabled={item.pending <= 0} onClick={() => openPay(item)}>
                        <Banknote className="size-4" /> صرف
                    </Button>
                ),
            },
        ],
        [months],
    );

    const paymentColumns = useMemo<ColumnDef<CommissionPayment>[]>(
        () => [
            {
                key: 'userName',
                header: 'الموظف',
                cell: (item) => <span className="font-medium">{item.userName ?? '—'}</span>,
            },
            {
                key: 'period',
                header: 'الفترة',
                cell: (item) => (
                    <span className="text-muted-foreground text-sm" dir="ltr">
                        {item.periodStart ? formatDate(item.periodStart) : '—'} → {item.periodEnd ? formatDate(item.periodEnd) : '—'}
                    </span>
                ),
            },
            {
                key: 'totalAmount',
                header: 'المبلغ',
                cell: (item) => <span className="font-semibold">{formatCurrency(Number(item.totalAmount))}</span>,
            },
            {
                key: 'paidByName',
                header: 'صرفها',
                cell: (item) => <span className="text-sm">{item.paidByName ?? '—'}</span>,
            },
            {
                key: 'paidAt',
                header: 'تاريخ الصرف',
                cell: (item) => (item.paidAt ? formatDate(item.paidAt) : '—'),
            },
        ],
        [],
    );

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="p-6">
                <div className="mb-6 flex items-center justify-between">
                    <h1 className="text-2xl font-bold">العمولات</h1>
                    <div className="flex flex-wrap items-center gap-2">
                        {/* Task 255: a month range with arrows like the date bar — previous before "from" and next after "to". */}
                        <div className="flex items-center gap-1">
                            <Button type="button" variant="outline" size="icon" className="size-9" aria-label="الفترة السابقة" onClick={() => stepRange(-1)}>
                                <ChevronRight className="size-4" />
                            </Button>
                            <Input
                                type="month"
                                className="w-40"
                                dir="ltr"
                                aria-label="من شهر"
                                value={filters.monthFrom}
                                max={filters.monthTo}
                                onChange={(e) => e.target.value && applyFilters({ monthFrom: e.target.value })}
                            />
                            <span className="text-muted-foreground px-1 text-sm">إلى</span>
                            <Input
                                type="month"
                                className="w-40"
                                dir="ltr"
                                aria-label="إلى شهر"
                                value={filters.monthTo}
                                min={filters.monthFrom}
                                max={currentMonth}
                                onChange={(e) => e.target.value && applyFilters({ monthTo: e.target.value })}
                            />
                            <Button
                                type="button"
                                variant="outline"
                                size="icon"
                                className="size-9"
                                aria-label="الفترة التالية"
                                disabled={filters.monthTo >= currentMonth}
                                onClick={() => stepRange(1)}
                            >
                                <ChevronLeft className="size-4" />
                            </Button>
                        </div>
                        {(
                            [
                                ['الشهر الحالي', currentMonth],
                                ['الشهر الماضي', shiftMonth(currentMonth, -1)],
                            ] as const
                        ).map(([label, month]) => (
                            <Button
                                key={label}
                                type="button"
                                size="sm"
                                variant={filters.monthFrom === month && filters.monthTo === month ? 'default' : 'outline'}
                                onClick={() => applyFilters({ monthFrom: month, monthTo: month })}
                            >
                                {label}
                            </Button>
                        ))}
                        {isSuperAdmin && branches.length > 0 && (
                            // Task 215: more than one branch — ?branch=3,7, and empty = all
                            // branches.
                            <Popover>
                                <PopoverTrigger asChild>
                                    <Button variant="outline" className="w-48 justify-between font-normal">
                                        {branchCount > 0 ? `${branchCount} فروع محددة` : 'كل الفروع'}
                                        <ChevronDown className="size-4 opacity-50" />
                                    </Button>
                                </PopoverTrigger>
                                <PopoverContent align="end" className="w-72">
                                    <FilterMultiSelect
                                        label="الفروع"
                                        value={filters.branch ?? ''}
                                        onChange={(branch) => applyFilters({ branch })}
                                        allLabel="كل الفروع"
                                        searchPlaceholder="ابحث عن فرع..."
                                        options={branches.map((b) => ({ value: b.id.toString(), label: b.name }))}
                                    />
                                </PopoverContent>
                            </Popover>
                        )}
                    </div>
                </div>

                <div className="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-5">
                    <Card>
                        <CardHeader className="pb-2">
                            <CardTitle className="text-muted-foreground flex items-center gap-2 text-sm font-medium">
                                <TrendingUp className="size-4" /> إجمالي العمولات
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <p className="text-2xl font-bold">{formatCurrency(summary.totalEarned)}</p>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="pb-2">
                            <CardTitle className="text-muted-foreground flex items-center gap-2 text-sm font-medium">
                                <Banknote className="size-4" /> المصروف
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <p className="text-2xl font-bold text-green-600">{formatCurrency(summary.totalPaid)}</p>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="pb-2">
                            <CardTitle className="text-muted-foreground flex items-center gap-2 text-sm font-medium">
                                <Wallet className="size-4" /> المستحق
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <p className="text-2xl font-bold text-amber-600">{formatCurrency(summary.pending)}</p>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="pb-2">
                            <CardTitle className="text-muted-foreground flex items-center gap-2 text-sm font-medium">
                                <Coins className="size-4" /> إجمالي الرواتب
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <p className="text-2xl font-bold">{formatCurrency(summary.totalSalaries)}</p>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="pb-2">
                            <CardTitle className="text-muted-foreground flex items-center gap-2 text-sm font-medium">
                                <WalletCards className="size-4" /> الرواتب + العمولات + الحوافز − الحسومات
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <p className="text-2xl font-bold">{formatCurrency(summary.totalNet)}</p>
                        </CardContent>
                    </Card>
                </div>

                <Card className="mb-6">
                    <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-2 space-y-0">
                        <CardTitle>العمولات حسب الموظف</CardTitle>
                        <AmountSortSelect value={sort} onChange={setSort} />
                    </CardHeader>
                    <CardContent>
                        <DataTable columns={employeeColumns} data={sortedEmployees} keyExtractor={(item) => item.userId} />
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader className="space-y-4">
                        <CardTitle>سجل صرف العمولات</CardTitle>
                        <div className="grid grid-cols-1 items-start gap-3 sm:grid-cols-3">
                            <FilterSelect
                                label="الموظف"
                                allLabel="كل الموظفين"
                                searchable
                                value={filters.paymentsUser ?? 'all'}
                                onChange={(paymentsUser) => applyFilters({ paymentsUser })}
                                options={paymentEmployees}
                            />
                            <DateRangeFields
                                fromLabel="تاريخ الصرف من"
                                toLabel="إلى"
                                from={filters.paymentsFrom ?? ''}
                                to={filters.paymentsTo ?? ''}
                                onFromChange={(paymentsFrom) => applyFilters({ paymentsFrom })}
                                onToChange={(paymentsTo) => applyFilters({ paymentsTo })}
                            />
                        </div>
                    </CardHeader>
                    <CardContent>
                        <DataTable
                            rowOffset={Number(payments.meta.from ?? 1) - 1}
                            columns={paymentColumns}
                            data={payments.data}
                            keyExtractor={(item) => item.id}
                        />
                        <TablePagination
                            currentPage={payments.meta.current_page as number}
                            totalPages={payments.meta.last_page as number}
                            totalItems={payments.meta.total as number}
                            from={payments.meta.from as number}
                            to={payments.meta.to as number}
                            onPageChange={(page) => {
                                router.reload({ data: { page } });
                            }}
                        />
                    </CardContent>
                </Card>
            </div>

            <CommissionPayModal key={paying?.userId ?? 'none'} open={payOpen} onOpenChange={setPayOpen} employee={paying} monthFrom={filters.monthFrom} monthTo={filters.monthTo} />
        </AppLayout>
    );
}
