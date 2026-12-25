import { destroy as destroyDeduction } from '@/actions/App/Http/Controllers/EmployeeDeductionController';
import { destroy, index, recalculate } from '@/actions/App/Http/Controllers/IncentiveController';
import { DataTable, TablePagination, type ColumnDef } from '@/components/data-table';
import DeductionFormModal from '@/components/incentives/deduction-form-modal';
import PayBonusModal from '@/components/incentives/pay-bonus-modal';
import PlanFormModal from '@/components/incentives/plan-form-modal';
import TierProgress from '@/components/incentives/tier-progress';
import { ActiveFilterChips, namesOf, type FilterChip } from '@/components/reports/active-filter-chips';
import DateRangeBar from '@/components/reports/date-range-bar';
import { FilterMultiSelect } from '@/components/reports/filter-fields';
import { FilterModal } from '@/components/reports/filter-modal';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { TableCell, TableRow } from '@/components/ui/table';
import { useReportFilters, type FilterValues } from '@/hooks/use-report-filters';
import AppLayout from '@/layouts/app-layout';
import { formatCurrency } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import {
    type DeductionReasonOption,
    type EmployeeDeduction,
    type EmployeeOption,
    type EnumOption,
    type IncentivePlan,
    type PaginatedEmployeeDeduction,
    type PaginatedIncentivePlan,
} from '@/types/incentive';
import { router } from '@inertiajs/react';
import { Minus, Pencil, Plus, RefreshCw, Trash2, Wallet } from 'lucide-react';
import { useMemo, useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'الحوافز والمكافآت', href: '/incentives' }];

const STATUS_VARIANT: Record<string, 'secondary' | 'default' | 'outline' | 'destructive'> = {
    active: 'secondary',
    achieved: 'default',
    missed: 'destructive',
    paid: 'outline',
};

interface Props {
    plans: PaginatedIncentivePlan;
    /** Task 74: the deductions log — a separate item below incentives. */
    deductions: PaginatedEmployeeDeduction;
    deductionsTotal: number;
    deductionReasons: DeductionReasonOption[];
    employees: EmployeeOption[];
    bonusTypes: EnumOption[];
    statuses: EnumOption[];
    branches?: { id: number; name: string }[] | null;
    filters: {
        employee?: string | null;
        status?: string | null;
        from?: string | null;
        to?: string | null;
        branch?: string | null;
    };
}

export default function IncentivesIndex({
    plans,
    deductions,
    deductionsTotal,
    deductionReasons,
    employees,
    bonusTypes,
    statuses,
    branches,
    filters,
}: Props) {
    const isSuperAdmin = Array.isArray(branches);
    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState<IncentivePlan | null>(null);
    const [deleting, setDeleting] = useState<IncentivePlan | null>(null);
    const [paying, setPaying] = useState<IncentivePlan | null>(null);
    const [deductionOpen, setDeductionOpen] = useState(false);
    // Task 126: the same dialog for recording and editing — the open entry or null.
    const [editingDeduction, setEditingDeduction] = useState<EmployeeDeduction | null>(null);
    const [deletingDeduction, setDeletingDeduction] = useState<EmployeeDeduction | null>(null);

    function openCreate() {
        setEditing(null);
        setFormOpen(true);
    }

    function openEdit(plan: IncentivePlan) {
        setEditing(plan);
        setFormOpen(true);
    }

    function handleDelete() {
        if (!deleting) return;
        router.delete(destroy.url(deleting), {
            preserveScroll: true,
            onFinish: () => setDeleting(null),
        });
    }

    function handleDeleteDeduction() {
        if (!deletingDeduction) return;
        router.delete(destroyDeduction.url(deletingDeduction), {
            preserveScroll: true,
            onFinish: () => setDeletingDeduction(null),
        });
    }

    function handleRecalculate() {
        router.post(recalculate.url(), {}, { preserveScroll: true });
    }

    const columns = useMemo<ColumnDef<IncentivePlan>[]>(
        () => [
            { key: 'employee', header: 'الموظف', cell: (p) => <span className="font-medium">{p.userName ?? '—'}</span> },
            ...(isSuperAdmin ? [{ key: 'branch', header: 'الفرع', cell: (p: IncentivePlan) => p.branchName ?? '—' }] : []),
            {
                key: 'period',
                header: 'الفترة',
                cell: (p) => (
                    <span className="tabular-nums" dir="ltr">
                        {p.periodLabel}
                    </span>
                ),
            },
            {
                key: 'target',
                header: 'الهدف',
                // One with tiers: each threshold with its bonus, and the reached one in bold.
                cell: (p) =>
                    p.tiers.length > 1 ? (
                        <div className="space-y-0.5 text-xs tabular-nums">
                            {p.tiers.map((t, i) => (
                                <div key={t.threshold} className={t.reached ? 'font-semibold' : 'text-muted-foreground'}>
                                    {formatCurrency(t.threshold)} ← {formatCurrency(t.bonus)}
                                    {/* Task 214: each tier with its payment status. */}
                                    {t.paidAt && (
                                        <span className="mr-1 font-normal text-green-600" title={`${t.paidAt} — ${t.paidBy ?? ''}`}>
                                            ✓ تم الصرف
                                        </span>
                                    )}
                                </div>
                            ))}
                        </div>
                    ) : (
                        <span className="tabular-nums">{formatCurrency(p.targetAmount)}</span>
                    ),
            },
            {
                key: 'achieved',
                header: 'المحقق',
                cell: (p) => (
                    <div className="min-w-28">
                        <div className="flex items-center justify-between gap-2 text-sm">
                            <span className="tabular-nums">{formatCurrency(p.achievedAmount)}</span>
                            <span className="text-muted-foreground text-xs tabular-nums">{p.progressPct}%</span>
                        </div>
                        <div className="mt-1">
                            <TierProgress plan={p} />
                        </div>
                    </div>
                ),
            },
            {
                key: 'bonus',
                header: 'المكافأة',
                cell: (p) => (
                    <div className="text-sm">
                        <span className="font-semibold tabular-nums">{formatCurrency(p.bonusAmount)}</span>
                        <span className="text-muted-foreground mr-1 text-xs">({p.bonusTypeLabel})</span>
                        {/* Task 230: what was paid by accumulation before the task may exceed what is due — it is not reclaimed, and is shown. */}
                        {p.paidAmount !== null && p.paidAmount !== p.bonusAmount && (
                            <div className="text-muted-foreground text-xs tabular-nums">صُرف {formatCurrency(p.paidAmount)}</div>
                        )}
                        {p.carryDue > 0 && (
                            <div className="text-destructive text-xs tabular-nums">يُخصم من المكافأة القادمة {formatCurrency(p.carryDue)}</div>
                        )}
                    </div>
                ),
            },
            {
                key: 'status',
                header: 'الحالة',
                cell: (p) => <Badge variant={STATUS_VARIANT[p.status] ?? 'secondary'}>{p.statusLabel}</Badge>,
            },
            {
                key: 'actions',
                header: '',
                headerClassName: 'w-32',
                cell: (p) => (
                    <div className="flex items-center justify-end gap-2">
                        {/* Task 230: a single button on the highest reached tier. */}
                        {p.payableNow > 0 && (
                            <Button size="sm" onClick={() => setPaying(p)}>
                                <Wallet className="h-3.5 w-3.5" /> صرف{p.tiers.length > 1 && ` ش${p.reachedTier}`}
                            </Button>
                        )}
                        {p.status !== 'paid' && !p.tiers.some((t) => t.paidAt) && (
                            <>
                                <Button variant="outline" size="sm" onClick={() => openEdit(p)}>
                                    <Pencil className="h-3.5 w-3.5" />
                                </Button>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    className="text-destructive hover:text-destructive"
                                    onClick={() => setDeleting(p)}
                                >
                                    <Trash2 className="h-3.5 w-3.5" />
                                </Button>
                            </>
                        )}
                    </div>
                ),
            },
        ],
        [isSuperAdmin],
    );

    const deductionColumns = useMemo<ColumnDef<EmployeeDeduction>[]>(
        () => [
            {
                key: 'deductedAt',
                header: 'التاريخ',
                cell: (d) => <span className="whitespace-nowrap tabular-nums">{d.deductedAt}</span>,
            },
            {
                key: 'userName',
                header: 'الموظف',
                cell: (d) => <span className="font-medium">{d.userName ?? '—'}</span>,
            },
            ...(isSuperAdmin
                ? [
                      {
                          key: 'branchName',
                          header: 'الفرع',
                          cell: (d: EmployeeDeduction) => d.branchName ?? '—',
                      },
                  ]
                : []),
            {
                key: 'amount',
                header: 'القيمة',
                cell: (d) => <span className="text-destructive font-semibold tabular-nums">{formatCurrency(d.amount)}</span>,
            },
            {
                key: 'reason',
                header: 'السبب',
                cell: (d) => <span className="text-sm">{d.reasonText}</span>,
            },
            {
                key: 'deductedBy',
                header: 'بواسطة',
                cell: (d) => d.deductedBy ?? '—',
            },
            {
                key: 'actions',
                header: '',
                headerClassName: 'w-24',
                cell: (d) => (
                    <div className="flex items-center justify-end gap-1.5">
                        <Button
                            variant="outline"
                            size="sm"
                            title="تعديل"
                            onClick={() => {
                                setEditingDeduction(d);
                                setDeductionOpen(true);
                            }}
                        >
                            <Pencil className="h-3.5 w-3.5" />
                        </Button>
                        <Button
                            variant="outline"
                            size="sm"
                            title="حذف"
                            className="text-destructive hover:text-destructive"
                            onClick={() => setDeletingDeduction(d)}
                        >
                            <Trash2 className="h-3.5 w-3.5" />
                        </Button>
                    </div>
                ),
            },
        ],
        [isSuperAdmin],
    );

    // The same filtering mechanism as the reports: all the differences are in the fields, so there
    // is no second copy of the draft and navigation logic. The range here starts empty — the list
    // opens on all periods.
    const defaults = useMemo<FilterValues>(() => ({ from: '', to: '', employee: '', branch: '', status: '' }), []);

    const applied: FilterValues = {
        from: filters.from ?? '',
        to: filters.to ?? '',
        employee: filters.employee ?? '',
        branch: filters.branch ?? '',
        status: filters.status ?? '',
    };
    const f = useReportFilters(index.url(), applied, defaults);

    const chips: FilterChip[] = [];
    if (f.isActive('branch')) {
        const name = namesOf(branches ?? [], applied.branch);
        chips.push({ key: 'branch', label: `الفرع: ${name}`, onRemove: () => f.remove('branch') });
    }
    if (f.isActive('employee')) {
        const name = namesOf(employees, applied.employee);
        chips.push({ key: 'employee', label: `الموظف: ${name}`, onRemove: () => f.remove('employee') });
    }
    if (f.isActive('status')) {
        const label = namesOf(
            statuses.map((s) => ({ id: s.value, name: s.label })),
            applied.status,
        );
        chips.push({ key: 'status', label: `الحالة: ${label}`, onRemove: () => f.remove('status') });
    }
    if (f.isActive('from')) {
        chips.push({ key: 'from', label: `من: ${applied.from}`, onRemove: () => f.remove('from') });
    }
    if (f.isActive('to')) {
        chips.push({ key: 'to', label: `إلى: ${applied.to}`, onRemove: () => f.remove('to') });
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="p-6">
                <div className="mb-6 flex items-center justify-between">
                    <h1 className="text-2xl font-bold">الحوافز والمكافآت</h1>
                    <Button variant="outline" size="sm" onClick={handleRecalculate}>
                        <RefreshCw className="size-4" /> تحديث المبيعات
                    </Button>
                </div>

                <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
                    <DateRangeBar filters={f} from={applied.from} to={applied.to} />
                    <div className="flex items-center gap-2">
                        <FilterModal open={f.open} onOpenChange={f.onOpenChange} onApply={f.apply} onReset={f.reset} activeCount={f.activeCount}>
                            {isSuperAdmin && (
                                <FilterMultiSelect
                                    label="الفرع"
                                    value={f.draft.branch}
                                    onChange={(v) => f.setField('branch', v)}
                                    allLabel="كل الفروع"
                                    options={branches!.map((b) => ({ value: b.id.toString(), label: b.name }))}
                                    searchPlaceholder="ابحث عن فرع..."
                                    collapsible
                                />
                            )}
                            <FilterMultiSelect
                                label="الموظف"
                                value={f.draft.employee}
                                onChange={(v) => f.setField('employee', v)}
                                allLabel="كل الموظفين"
                                options={employees.map((e) => ({ value: e.id.toString(), label: e.name }))}
                                searchPlaceholder="ابحث عن موظف..."
                                collapsible
                            />
                            <FilterMultiSelect
                                label="الحالة"
                                value={f.draft.status}
                                onChange={(v) => f.setField('status', v)}
                                allLabel="كل الحالات"
                                options={statuses}
                                searchPlaceholder="ابحث عن حالة..."
                                collapsible
                            />
                        </FilterModal>
                        <Button size="sm" onClick={openCreate}>
                            <Plus className="size-4" /> خطة حوافز
                        </Button>
                    </div>
                </div>

                <ActiveFilterChips chips={chips} />

                <DataTable rowOffset={Number(plans.meta.from ?? 1) - 1} columns={columns} data={plans.data} keyExtractor={(p) => p.id} />

                <TablePagination
                    currentPage={plans.meta.current_page as number}
                    totalPages={plans.meta.last_page as number}
                    totalItems={plans.meta.total as number}
                    from={plans.meta.from as number}
                    to={plans.meta.to as number}
                    onPageChange={(page) => router.reload({ data: { page } })}
                />

                {/* Task 74: deductions. Deliberately a separate item — it reduces neither a row in
                    commission_ledger nor a paid bonus, since both are immutable tables. It is shown
                    here next to what is due and rewrites no published figure. */}
                <div className="mt-10 mb-4 flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 className="text-xl font-bold">الخصومات</h2>
                        <p className="text-muted-foreground text-sm">
                            حسمٌ تطبّقه الإدارة بسببه وقيمته. يُعدَّل بعد تسجيله — قيمةً وسبباً وتاريخاً، وكلُّ تعديلٍ مكتوبٌ في سجلّه — ويُحذف إن
                            سُجّل خطأً.
                        </p>
                    </div>
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => {
                            setEditingDeduction(null);
                            setDeductionOpen(true);
                        }}
                    >
                        <Minus className="size-4" /> تسجيل حسم
                    </Button>
                </div>

                <DataTable
                    rowOffset={Number(deductions.meta.from ?? 1) - 1}
                    columns={deductionColumns}
                    data={deductions.data}
                    keyExtractor={(d) => d.id}
                    footer={
                        <TableRow>
                            <TableCell />
                            <TableCell className="font-bold whitespace-nowrap">الإجمالي — حسب التصفية</TableCell>
                            <TableCell />
                            {isSuperAdmin && <TableCell />}
                            <TableCell className="font-bold tabular-nums">{formatCurrency(deductionsTotal)}</TableCell>
                            <TableCell />
                            <TableCell />
                            <TableCell />
                        </TableRow>
                    }
                />

                <TablePagination
                    currentPage={deductions.meta.current_page as number}
                    totalPages={deductions.meta.last_page as number}
                    totalItems={deductions.meta.total as number}
                    from={deductions.meta.from as number}
                    to={deductions.meta.to as number}
                    onPageChange={(page) => router.reload({ data: { deductionsPage: page } })}
                />
            </div>

            <Dialog open={!!deleting} onOpenChange={(open) => !open && setDeleting(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>تأكيد الحذف</DialogTitle>
                        <DialogDescription>
                            هل أنت متأكد من حذف خطة حوافز «{deleting?.userName}» للفترة {deleting?.periodLabel}؟
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeleting(null)}>
                            إلغاء
                        </Button>
                        <Button variant="destructive" onClick={handleDelete}>
                            حذف
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={!!deletingDeduction} onOpenChange={(open) => !open && setDeletingDeduction(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>تأكيد حذف الحسم</DialogTitle>
                        <DialogDescription>
                            هل أنت متأكد من حذف حسم «{deletingDeduction?.userName}» بمبلغ{' '}
                            {deletingDeduction ? formatCurrency(deletingDeduction.amount) : ''} بتاريخ {deletingDeduction?.deductedAt}؟ لن يظهر بعدها
                            في الكشوف ولا في الإجمالي.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeletingDeduction(null)}>
                            إلغاء
                        </Button>
                        <Button variant="destructive" onClick={handleDeleteDeduction}>
                            حذف
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <PlanFormModal
                key={editing?.id ?? 'create'}
                open={formOpen}
                onOpenChange={setFormOpen}
                plan={editing ?? undefined}
                employees={employees}
                bonusTypes={bonusTypes}
            />

            <PayBonusModal key={paying?.id ?? 'none'} open={!!paying} onOpenChange={(open) => !open && setPaying(null)} plan={paying} />

            <DeductionFormModal
                // Task 126: a key per entry — it remounts the dialog so its fields are initialized
                // from the open row, without a manual reset in useEffect.
                key={editingDeduction?.id ?? 'new'}
                open={deductionOpen}
                onOpenChange={setDeductionOpen}
                editing={editingDeduction}
                employees={employees}
                reasons={deductionReasons}
            />
        </AppLayout>
    );
}
