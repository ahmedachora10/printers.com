import { destroy, index, toggleStatus } from '@/actions/App/Http/Controllers/ExpenseCategoryController';
import ExpenseCategoryFormModal from '@/components/expense-categories/expense-category-form-modal';
import { DataTable, TablePagination, type ColumnDef } from '@/components/data-table';
import { scopeLabel } from '@/components/branch-scope-field';
import { FilterBar } from '@/components/filter-bar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { type PaginatedExpenseCategory, type ExpenseCategory } from '@/types/expense-category';
import { router } from '@inertiajs/react';
import { Plus, Pencil, Trash2 } from 'lucide-react';
import { useMemo, useRef, useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'فئات المصروفات', href: '/expense-categories' },
];

interface Props {
    items: PaginatedExpenseCategory;
    /**
     * For the super admin alone — the scope column, the branch filter and the branch picker when
     * adding.
     */
    branches: { id: number; name: string }[] | null;
    filters: {
        search?: string;
        status?: string;
        branch_id?: string;
    };
}

export default function ExpenseCategoriesIndex({ items, branches, filters }: Props) {
    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState<ExpenseCategory | null>(null);
    const [deleting, setDeleting] = useState<ExpenseCategory | null>(null);

    function openCreate() {
        setEditing(null);
        setFormOpen(true);
    }

    function openEdit(item: ExpenseCategory) {
        setEditing(item);
        setFormOpen(true);
    }

    function handleToggleStatus(item: ExpenseCategory) {
        router.patch(toggleStatus.url(item), {}, { preserveScroll: true });
    }

    function handleDelete() {
        if (!deleting) return;
        router.delete(destroy.url(deleting), {
            onFinish: () => setDeleting(null),
        });
    }

    const columns = useMemo<ColumnDef<ExpenseCategory>[]>(
        () => [
            {
                key: 'name',
                header: 'اسم الفئة',
                sortable: true,
                cell: (item) => (
                    <span className="flex items-center gap-2 font-medium">
                        {item.name}
                        {/* The branch manager sees a general or shared category and does not own it. */}
                        {!branches && !item.canEdit && (
                            <Badge variant="outline" className="text-muted-foreground font-normal">
                                {item.branches?.length ? 'مشتركة' : 'عامة'}
                            </Badge>
                        )}
                    </span>
                ),
            },
            ...(branches
                ? [
                      {
                          key: 'branches',
                          header: 'النطاق',
                          cell: (item: ExpenseCategory) => scopeLabel(item),
                      },
                  ]
                : []),
            {
                key: 'isActive',
                header: 'الحالة',
                cell: (item) => {
                    const badge = item.isActive ? (
                        <Badge variant="outline" className="gap-1.5 border-green-200 bg-green-50 text-green-700">
                            <span className="inline-block size-1.5 rounded-full bg-green-500" />
                            نشطة
                        </Badge>
                    ) : (
                        <Badge variant="outline" className="gap-1.5 border-border bg-muted/60 text-muted-foreground">
                            <span className="inline-block size-1.5 rounded-full bg-muted-foreground/50" />
                            غير نشطة
                        </Badge>
                    );

                    return item.canEdit ? (
                        <button onClick={() => handleToggleStatus(item)} className="cursor-pointer">
                            {badge}
                        </button>
                    ) : (
                        badge
                    );
                },
            },
            {
                key: 'actions',
                header: '',
                headerClassName: 'w-24',
                cell: (item) =>
                    item.canEdit && (
                        <div className="flex items-center gap-2">
                            <Button variant="outline" size="sm" onClick={() => openEdit(item)}>
                                <Pencil className="h-3.5 w-3.5" />
                            </Button>
                            <Button
                                variant="outline"
                                size="sm"
                                className="text-destructive hover:text-destructive"
                                onClick={() => setDeleting(item)}
                            >
                                <Trash2 className="h-3.5 w-3.5" />
                            </Button>
                        </div>
                    ),
            },
        ],
        [branches],
    );

    const [search, setSearch] = useState(filters.search ?? '');
    const [filterValues, setFilterValues] = useState<Record<string, string>>({
        status: filters.status ?? '',
        branch_id: filters.branch_id ?? '',
    });
    const searchTimeout = useRef<ReturnType<typeof setTimeout>>(null);

    const reload = (values: Record<string, string>) =>
        router.get(index.url(), Object.fromEntries(Object.entries(values).filter(([, v]) => v)), { preserveState: true, replace: true });

    const handleSearchChange = (value: string) => {
        setSearch(value);
        if (searchTimeout.current) clearTimeout(searchTimeout.current);
        searchTimeout.current = setTimeout(() => reload({ ...filterValues, search: value }), 400);
    };

    const handleFilterChange = (key: string, val: string) => {
        const next = { ...filterValues, [key]: val };
        setFilterValues(next);
        reload({ ...next, search });
    };

    const handleClearAll = () => {
        setSearch('');
        setFilterValues({ status: '', branch_id: '' });
        if (searchTimeout.current) clearTimeout(searchTimeout.current);
        router.get(index.url(), {}, { preserveState: true, replace: true });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="p-6">
                <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
                    <h1 className="text-2xl font-bold">فئات المصروفات</h1>
                    <Button size="sm" onClick={openCreate}>
                        <Plus className="size-4" /> إضافة فئة
                    </Button>
                </div>

                <div className="mb-6">
                    <FilterBar
                        searchable
                        searchPlaceholder="بحث في الفئات..."
                        searchValue={search}
                        onSearchChange={handleSearchChange}
                        filters={[
                            {
                                key: 'status',
                                placeholder: 'الحالة',
                                options: [
                                    { value: '1', label: 'نشطة' },
                                    { value: '0', label: 'غير نشطة' },
                                ],
                            },
                            ...(branches
                                ? [
                                      {
                                          key: 'branch_id',
                                          placeholder: 'النطاق',
                                          options: [
                                              { value: 'global', label: 'عامة' },
                                              ...branches.map((b) => ({ value: b.id.toString(), label: b.name })),
                                          ],
                                      },
                                  ]
                                : []),
                        ]}
                        filterValues={filterValues}
                        onFilterChange={handleFilterChange}
                        onClearAll={handleClearAll}
                    />
                </div>

                <DataTable
                    rowOffset={Number(items.meta.from ?? 1) - 1}
                    columns={columns}
                    data={items.data}
                    keyExtractor={(item) => item.id}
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

            <Dialog open={!!deleting} onOpenChange={(open) => !open && setDeleting(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>تأكيد الحذف</DialogTitle>
                        <DialogDescription>
                            هل أنت متأكد من حذف فئة "{deleting?.name}"؟ لا يمكن التراجع عن هذا الإجراء.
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

            <ExpenseCategoryFormModal
                key={editing?.id ?? 'create'}
                open={formOpen}
                onOpenChange={setFormOpen}
                expenseCategory={editing ?? undefined}
                branches={branches}
            />
        </AppLayout>
    );
}
