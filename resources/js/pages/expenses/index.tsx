import { accept, approve, approveAll, attachments, destroy, index, reject, unapprove } from '@/actions/App/Http/Controllers/ExpenseController';
import { DataTable, TablePagination, type ColumnDef } from '@/components/data-table';
import ExpenseFormModal from '@/components/expenses/expense-form-modal';
import { FilterBar } from '@/components/filter-bar';
import { CancelSettlementDialog } from '@/components/shipping/settle-dialogs';
import DateRangeBar from '@/components/reports/date-range-bar';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Combobox } from '@/components/ui/combobox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { TableCell, TableRow } from '@/components/ui/table';
import { useReportFilters, type FilterValues } from '@/hooks/use-report-filters';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { type BankAccountOption, type Expense, type PaginatedExpense } from '@/types/expense';
import { Link, router, usePage } from '@inertiajs/react';
import { Check, CheckCheck, CheckCircle2, Eye, FileArchive, Paperclip, Pencil, Plus, Trash2, Undo2, X } from 'lucide-react';
import { useMemo, useRef, useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'المصروفات', href: '/expenses' }];

interface Category {
    id: number;
    name: string;
    branchIds: number[];
}

interface Props {
    items: PaginatedExpense;
    periodTotal: number;
    /** Task 113 — the unapproved ones under the current filters, for the approve all dialog */
    pendingSummary: { count: number; total: number };
    canApproveAll: boolean;
    /** Task 161 — expenses with an attachment under the current filters. */
    attachmentsCount: number;
    categories: Category[];
    /** Task 187 — the branch's bank accounts: the list's filter and the dialog's picker. */
    bankAccounts: BankAccountOption[];
    /**
     * Task 198 — the branches' drivers for changing a settlement expense's driver; empty for
     * whoever does not edit it.
     */
    deliveryProviders: { id: number; name: string; branchId: number }[];
    /** Task 123 — the expense source filter's options, from ExpenseSourceEnum. */
    sources: { value: string; label: string }[];
    branches?: { id: number; name: string }[] | null;
    filters: {
        search?: string;
        expense_category_id?: string;
        approval?: string;
        paid_from?: string;
        bank_account_id?: string;
        /** The range actually applied — today when the screen is opened without a range (Task 104) */
        from?: string | null;
        to?: string | null;
        /** 'all' = "all periods" explicitly; empty now means today */
        range?: 'all' | null;
    };
    defaultDate: string;
}

function formatSar(value: number): string {
    return value.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' ر.س';
}

/** "15/08" from YYYY-MM-DD — day/month are enough in the filter bar. */
function shortDate(iso: string): string {
    const [, month, day] = iso.split('-');

    return `${day}/${month}`;
}

/**
 * The description of the range applied to the period total. Without a range the user reads the
 * number as today's expense, so they are told explicitly that it is all periods.
 */
function rangeLabel(from: string, to: string): string {
    if (!from && !to) return 'كل الفترات';
    if (from && to) return `${shortDate(from)} — ${shortDate(to)}`;

    return from ? `من ${shortDate(from)}` : `حتى ${shortDate(to)}`;
}

export default function ExpensesIndex({ items, periodTotal, pendingSummary, canApproveAll, attachmentsCount, categories, bankAccounts, deliveryProviders, sources, branches, filters, defaultDate }: Props) {
    const [approvingAll, setApprovingAll] = useState(false);
    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState<Expense | null>(null);
    const [deleting, setDeleting] = useState<Expense | null>(null);
    // Task 198: deleting a settlement expense = cancelling it with a recorded reason, from the
    // delivery statement's own dialog.
    const [cancellingSettlement, setCancellingSettlement] = useState<Expense | null>(null);
    // Task 157: rejecting an employee's request with a reason that reaches them in the
    // notification.
    const [rejecting, setRejecting] = useState<Expense | null>(null);
    const [rejectReason, setRejectReason] = useState('');
    const [accepting, setAccepting] = useState<Expense | null>(null);
    const [acceptCategory, setAcceptCategory] = useState('');
    const acceptError = usePage().props.errors.expense_category_id;

    function openCreate() {
        setEditing(null);
        setFormOpen(true);
    }

    function openEdit(item: Expense) {
        setEditing(item);
        setFormOpen(true);
    }

    function handleDelete() {
        if (!deleting) return;
        router.delete(destroy.url(deleting), {
            preserveScroll: true,
            onFinish: () => setDeleting(null),
        });
    }

    const columns = useMemo<ColumnDef<Expense>[]>(
        () => [
            {
                key: 'date',
                header: 'التاريخ',
                cell: (item) => <span className="whitespace-nowrap tabular-nums">{item.dateLabel}</span>,
            },
            {
                key: 'category',
                header: 'الفئة',
                cell: (item) => <span className="font-medium">{item.categoryName ?? 'بلا فئة — يحدّدها المحاسب'}</span>,
            },
            {
                key: 'supplier',
                header: 'المورّد',
                cell: (item) => item.supplierName ?? '—',
            },
            {
                key: 'qty',
                header: 'الكمية',
                cell: (item) => <span className="tabular-nums">{item.qty}</span>,
            },
            {
                key: 'unitPrice',
                header: 'سعر الوحدة',
                cell: (item) => <span className="tabular-nums">{formatSar(item.unitPrice)}</span>,
            },
            {
                key: 'total',
                header: 'الإجمالي',
                cell: (item) => <span className="font-semibold tabular-nums">{formatSar(item.total)}</span>,
            },
            {
                key: 'links',
                header: 'المرفق / الطلب',
                cell: (item) => (
                    <div className="flex items-center gap-2 whitespace-nowrap">
                        {/* A bare tag, not Link: the destination is a file from the private disk,
                            not an Inertia page. Task 197: the clip opens a list of all the
                            attachments, each previewed in its own tab. */}
                        {item.attachments.length > 0 && (
                            <DropdownMenu dir="rtl">
                                <DropdownMenuTrigger className="text-primary inline-flex items-center gap-0.5" aria-label="المرفقات">
                                    <Paperclip className="size-4" />
                                    {item.attachments.length > 1 && <span className="text-xs tabular-nums">{item.attachments.length}</span>}
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="start" className="max-w-72">
                                    {item.attachments.map((a) => (
                                        <DropdownMenuItem key={a.id} asChild>
                                            <a href={a.url} target="_blank" rel="noopener noreferrer">
                                                <Paperclip className="size-4 shrink-0" />
                                                <span className="truncate" dir="ltr">
                                                    {a.name}
                                                </span>
                                            </a>
                                        </DropdownMenuItem>
                                    ))}
                                </DropdownMenuContent>
                            </DropdownMenu>
                        )}
                        {item.invoices.map((invoice) => (
                            <Link key={invoice.id} href={`/invoices/service/${invoice.id}`} className="text-primary hover:underline" dir="ltr">
                                {invoice.invoiceNumber}
                            </Link>
                        ))}
                        {item.attachments.length === 0 && item.invoices.length === 0 && '—'}
                    </div>
                ),
            },
            {
                key: 'paidFrom',
                header: 'المصدر',
                cell: (item) => (
                    <div className="flex flex-col items-start gap-0.5">
                        <Badge variant={item.paidFrom === 'cash_drawer' ? 'secondary' : 'outline'} className="whitespace-nowrap">
                            {item.paidFrom === 'cash_drawer' ? 'نقد' : 'تحويل'}
                        </Badge>
                        {/* Task 187 */}
                        {item.bankAccountName && <span className="text-muted-foreground text-xs">{item.bankAccountName}</span>}
                    </div>
                ),
            },
            {
                key: 'user',
                header: 'بواسطة',
                cell: (item) => item.userName ?? '—',
            },
            {
                key: 'approval',
                header: 'الحالة',
                cell: (item) =>
                    item.pendingRequest ? (
                        <Badge variant="outline" className="whitespace-nowrap text-sky-700" title={`طلب ${item.requestedByName ?? ''}`}>
                            طلب موظف
                        </Badge>
                    ) : item.approvedAt ? (
                        <Badge variant="secondary" className="whitespace-nowrap text-green-700" title={`${item.approvedByName ?? ''} — ${item.approvedAt}`}>
                            معتمد
                        </Badge>
                    ) : (
                        <Badge variant="outline" className="whitespace-nowrap text-amber-600">
                            غير معتمد
                        </Badge>
                    ),
            },
            {
                key: 'actions',
                header: '',
                headerClassName: 'w-24',
                cell: (item) => (
                    <div className="flex items-center gap-2">
                        {item.canAccept && (
                            <>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() => {
                                        // Task 259: a request without a category is accepted after
                                        // choosing one.
                                        if (item.expenseCategoryId === null) {
                                            setAcceptCategory('');
                                            setAccepting(item);
                                        } else {
                                            router.post(accept.url(item), {}, { preserveScroll: true });
                                        }
                                    }}
                                >
                                    <Check className="h-3.5 w-3.5" /> قبول
                                </Button>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    className="text-destructive hover:text-destructive"
                                    onClick={() => {
                                        setRejectReason('');
                                        setRejecting(item);
                                    }}
                                >
                                    رفض
                                </Button>
                            </>
                        )}
                        {item.canApprove && (
                            <Button variant="outline" size="sm" onClick={() => router.post(approve.url(item), {}, { preserveScroll: true })}>
                                <CheckCircle2 className="h-3.5 w-3.5" /> اعتماد
                            </Button>
                        )}
                        {item.canUnapprove && (
                            <Button
                                variant="outline"
                                size="sm"
                                title="إلغاء الاعتماد"
                                onClick={() => router.post(unapprove.url(item), {}, { preserveScroll: true })}
                            >
                                <Undo2 className="h-3.5 w-3.5" />
                            </Button>
                        )}
                        {/* Task 186: without edit permission ⇒ "view" opens the same dialog read-only. */}
                        <Button variant="outline" size="sm" title={item.canUpdate ? 'تعديل' : 'عرض'} onClick={() => openEdit(item)}>
                            {item.canUpdate ? <Pencil className="h-3.5 w-3.5" /> : <Eye className="h-3.5 w-3.5" />}
                        </Button>
                        {(item.canDelete || (item.deliveryProviderId !== null && item.canUpdate)) && (
                            <Button
                                variant="outline"
                                size="sm"
                                className="text-destructive hover:text-destructive"
                                onClick={() => (item.deliveryProviderId !== null ? setCancellingSettlement(item) : setDeleting(item))}
                            >
                                <Trash2 className="h-3.5 w-3.5" />
                            </Button>
                        )}
                    </div>
                ),
            },
        ],
        [],
    );

    // The date range goes through useReportFilters (like the other screens), while search and
    // category stay on FilterBar's deferred mechanism. The from/to keys are already supported by
    // the server, and buildQuery below carries them with every navigation, so the range is not lost
    // when searching.
    //
    // Task 104: today is the default value for both fields, so it does not count as an applied
    // filter. `range` is deliberately outside the hook's keys: the hook drops whatever equals its
    // default, so if it carried range=all it would stay stuck after choosing "today" from the bar.
    const dateDefaults = useMemo<FilterValues>(
        () => ({ search: '', expense_category_id: '', from: defaultDate, to: defaultDate }),
        [defaultDate],
    );
    const applied: FilterValues = {
        search: filters.search ?? '',
        expense_category_id: filters.expense_category_id ?? '',
        from: filters.from ?? '',
        to: filters.to ?? '',
    };
    const dateFilters = useReportFilters(index.url(), applied, dateDefaults);
    const showsAllPeriods = filters.range === 'all';
    const { error, success } = usePage<SharedData>().props;

    const [search, setSearch] = useState(filters.search ?? '');
    const [filterValues, setFilterValues] = useState<Record<string, string>>({
        expense_category_id: filters.expense_category_id ?? '',
        approval: filters.approval ?? '',
        paid_from: filters.paid_from ?? '',
        bank_account_id: filters.bank_account_id ?? '',
    });
    const searchTimeout = useRef<ReturnType<typeof setTimeout>>(null);

    const buildQuery = (overrides: Record<string, string | undefined>) => {
        const params: Record<string, string> = {};
        const merged = {
            search,
            expense_category_id: filterValues.expense_category_id,
            approval: filterValues.approval,
            paid_from: filterValues.paid_from,
            bank_account_id: filterValues.bank_account_id,
            from: filters.from ?? undefined,
            to: filters.to ?? undefined,
            range: filters.range ?? undefined,
            ...overrides,
        };
        Object.entries(merged).forEach(([key, value]) => {
            if (value) params[key] = value;
        });
        return params;
    };

    const handleSearchChange = (value: string) => {
        setSearch(value);
        if (searchTimeout.current) clearTimeout(searchTimeout.current);
        searchTimeout.current = setTimeout(() => {
            router.get(index.url(), buildQuery({ search: value }), { preserveState: true, replace: true });
        }, 400);
    };

    const handleFilterChange = (key: string, val: string) => {
        const next = { ...filterValues, [key]: val };
        setFilterValues(next);
        router.get(index.url(), buildQuery({ [key]: val }), { preserveState: true, replace: true });
    };

    const handleClearAll = () => {
        setSearch('');
        setFilterValues({ expense_category_id: '', approval: '', paid_from: '', bank_account_id: '' });
        if (searchTimeout.current) clearTimeout(searchTimeout.current);
        router.get(index.url(), {}, { preserveState: true, replace: true });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="p-6">
                <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
                    <div className="flex flex-wrap items-center gap-3">
                        <h1 className="text-2xl font-bold">المصروفات</h1>
                        <div className="bg-muted/40 rounded-lg border px-4 py-2 text-sm">
                            <div className="flex items-baseline gap-2">
                                <span className="text-muted-foreground">إجمالي الفترة: </span>
                                <span className="font-bold tabular-nums">{formatSar(periodTotal)}</span>
                            </div>
                            <p className="text-muted-foreground text-xs">{rangeLabel(applied.from, applied.to)}</p>
                        </div>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        {/* Task 161: the list's own filters, so only what is seen is downloaded. */}
                        {attachmentsCount > 0 && (
                            <Button size="sm" variant="outline" asChild>
                                <a href={attachments.url({ query: buildQuery({}) })}>
                                    <FileArchive className="size-4" /> تنزيل المرفقات ({attachmentsCount})
                                </a>
                            </Button>
                        )}
                        {canApproveAll && pendingSummary.count > 0 && (
                            <Button size="sm" variant="outline" onClick={() => setApprovingAll(true)}>
                                <CheckCheck className="size-4" /> اعتماد جميع المصروفات
                            </Button>
                        )}
                        <Button size="sm" onClick={openCreate}>
                            <Plus className="size-4" /> تسجيل مصروف
                        </Button>
                    </div>
                </div>

                <Card className="mb-3 flex flex-wrap items-center justify-between gap-x-4 gap-y-3 rounded-md px-4 py-3.5 sm:px-5">
                    <DateRangeBar filters={dateFilters} from={applied.from} to={applied.to} />
                    {!showsAllPeriods && (
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            onClick={() =>
                                router.get(index.url(), buildQuery({ from: undefined, to: undefined, range: 'all' }), {
                                    preserveState: true,
                                    replace: true,
                                })
                            }
                        >
                            <X className="size-3" /> كل الفترات
                        </Button>
                    )}
                </Card>

                {typeof error === 'string' && <p role="alert" className="mb-3 text-sm text-rose-600">{error}</p>}
                {typeof success === 'string' && <p role="status" className="mb-3 text-sm text-emerald-600">{success}</p>}

                <div className="mb-6">
                    <FilterBar
                        searchable
                        searchPlaceholder="بحث بالمورّد أو مرجع الإيصال..."
                        searchValue={search}
                        onSearchChange={handleSearchChange}
                        filters={[
                            {
                                key: 'expense_category_id',
                                placeholder: 'الفئة',
                                options: categories.map((c) => ({ value: c.id.toString(), label: c.name })),
                            },
                            {
                                key: 'approval',
                                placeholder: 'الحالة',
                                options: [
                                    { value: 'pending', label: 'غير معتمد' },
                                    { value: 'approved', label: 'معتمد' },
                                    { value: 'requested', label: 'طلبات الموظفين' },
                                ],
                            },
                            // Task 123 — the expense source. It goes through the same query, so the
                            // approve all expenses button respects it.
                            {
                                key: 'paid_from',
                                placeholder: 'المصدر',
                                options: sources,
                            },
                            // Task 187 — transfers from a specific account.
                            ...(bankAccounts.length > 0
                                ? [{
                                      key: 'bank_account_id',
                                      placeholder: 'الحساب البنكي',
                                      options: bankAccounts.map((a) => ({ value: a.id.toString(), label: a.name })),
                                  }]
                                : []),
                        ]}
                        filterValues={filterValues}
                        onFilterChange={handleFilterChange}
                        onClearAll={handleClearAll}
                    />
                </div>

                {/* The totals row reads periodTotal coming from the server, not the sum of the
                    visible page's rows: the table is paginated, and a number summing the page alone
                    would have contradicted the period total card above it. The unit price is not
                    summed (an average, not a sum), nor is the quantity (liters, pieces and cartons
                    together). */}
                <DataTable
                    rowOffset={Number(items.meta.from ?? 1) - 1}
                    columns={columns}
                    data={items.data}
                    keyExtractor={(item) => item.id}
                    footer={
                        <TableRow>
                            <TableCell />
                            <TableCell className="font-bold whitespace-nowrap">الإجمالي — {rangeLabel(applied.from, applied.to)}</TableCell>
                            <TableCell />
                            <TableCell />
                            <TableCell />
                            <TableCell />
                            <TableCell className="font-bold tabular-nums">{formatSar(periodTotal)}</TableCell>
                            <TableCell />
                            <TableCell />
                            <TableCell />
                            <TableCell />
                            <TableCell />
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
                        router.reload({ data: { page } });
                    }}
                />
            </div>

            <Dialog open={approvingAll} onOpenChange={setApprovingAll}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>اعتماد جميع المصروفات</DialogTitle>
                        <DialogDescription>
                            هل أنت متأكد من اعتماد جميع المصروفات؟ بعد الاعتماد لن يتمكن المحاسب من تعديلها أو حذفها. ({pendingSummary.count} مصروف
                            بمجموع {formatSar(pendingSummary.total)})
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setApprovingAll(false)}>
                            إلغاء
                        </Button>
                        <Button
                            onClick={() =>
                                router.post(approveAll.url(), buildQuery({}), { preserveScroll: true, onFinish: () => setApprovingAll(false) })
                            }
                        >
                            اعتماد
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={!!deleting} onOpenChange={(open) => !open && setDeleting(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>تأكيد الحذف</DialogTitle>
                        <DialogDescription>هل أنت متأكد من حذف هذا المصروف؟ لا يمكن التراجع عن هذا الإجراء.</DialogDescription>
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

            <Dialog open={!!accepting} onOpenChange={(open) => !open && setAccepting(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>قبول طلب المصروف</DialogTitle>
                        <DialogDescription>حدّد فئة المصروف قبل قبول طلب {accepting?.requestedByName ?? 'الموظف'}.</DialogDescription>
                    </DialogHeader>
                    <div className="space-y-1">
                        <Combobox
                            id="accept-category"
                            inline
                            options={categories
                                .filter((c) => c.branchIds.length === 0 || c.branchIds.includes(accepting?.branchId ?? 0))
                                .map((c) => ({ value: c.id.toString(), label: c.name }))}
                            value={acceptCategory}
                            onChange={setAcceptCategory}
                            placeholder="اختر الفئة"
                            searchPlaceholder="ابحث باسم الفئة..."
                            triggerClassName="w-full"
                        />
                        <InputError message={acceptError} />
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setAccepting(null)}>
                            إلغاء
                        </Button>
                        <Button
                            disabled={!acceptCategory}
                            onClick={() =>
                                accepting &&
                                router.post(
                                    accept.url(accepting),
                                    { expense_category_id: acceptCategory },
                                    { preserveScroll: true, onSuccess: () => setAccepting(null) },
                                )
                            }
                        >
                            <Check className="h-3.5 w-3.5" /> قبول
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={!!rejecting} onOpenChange={(open) => !open && setRejecting(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>رفض طلب المصروف</DialogTitle>
                        <DialogDescription>يُحذف الطلب ويصل السبب إلى {rejecting?.requestedByName ?? 'الموظف'}.</DialogDescription>
                    </DialogHeader>
                    <textarea
                        rows={3}
                        value={rejectReason}
                        onChange={(e) => setRejectReason(e.target.value)}
                        placeholder="سبب الرفض"
                        maxLength={500}
                        className="border-input bg-background placeholder:text-muted-foreground focus-visible:ring-ring flex w-full rounded-md border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none"
                    />
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setRejecting(null)}>
                            إلغاء
                        </Button>
                        <Button
                            variant="destructive"
                            disabled={!rejectReason.trim()}
                            onClick={() =>
                                rejecting &&
                                router.post(reject.url(rejecting), { reason: rejectReason }, { preserveScroll: true, onSuccess: () => setRejecting(null) })
                            }
                        >
                            رفض
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {cancellingSettlement && (
                <CancelSettlementDialog
                    row={{ invoiceNumber: cancellingSettlement.invoices[0]?.invoiceNumber ?? '', settlement: { expenseId: cancellingSettlement.id } }}
                    onClose={() => setCancellingSettlement(null)}
                />
            )}

            <ExpenseFormModal
                key={editing?.id ?? 'create'}
                open={formOpen}
                onOpenChange={setFormOpen}
                expense={editing ?? undefined}
                categories={categories}
                bankAccounts={bankAccounts}
                deliveryProviders={deliveryProviders}
                branches={branches}
            />
        </AppLayout>
    );
}
