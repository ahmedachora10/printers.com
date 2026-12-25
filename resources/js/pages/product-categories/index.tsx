import categoryRoutes, { destroy, index, toggleStatus } from '@/actions/App/Http/Controllers/ProductCategoryController';
import { scopeLabel, type BranchScoped } from '@/components/branch-scope-field';
import { SelectableName } from '@/components/bulk-select';
import { DataTable, TablePagination, type ColumnDef } from '@/components/data-table';
import { FilterBar } from '@/components/filter-bar';
import ImportDialog from '@/components/import/import-dialog';
import InputError from '@/components/input-error';
import ProductCategoryFormModal from '@/components/product-categories/product-category-form-modal';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Combobox } from '@/components/ui/combobox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { type PaginatedProductCategory, type ProductCategory } from '@/types/product-category';
import { router } from '@inertiajs/react';
import { Combine, Download, Pencil, Plus, Trash2, Upload } from 'lucide-react';
import { useMemo, useRef, useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'فئات المنتجات', href: '/product-categories' }];

interface Props {
    items: PaginatedProductCategory;
    /** For the super admin alone — the category's scope and its filter (Task 237). */
    branches: { id: number; name: string }[] | null;
    /** Task 287: for the super admin alone — where a deleted category's products can move to. */
    moveTargets: (BranchScoped & { id: number; name: string })[] | null;
    filters: {
        search?: string;
        status?: string;
        branch_id?: string | null;
    };
}

export default function ProductCategoriesIndex({ items, branches, moveTargets, filters }: Props) {
    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState<ProductCategory | null>(null);
    const [deleting, setDeleting] = useState<ProductCategory | null>(null);
    const [deleteError, setDeleteError] = useState<string>();
    const [moveTo, setMoveTo] = useState('');
    const [importOpen, setImportOpen] = useState(false);
    // Task 262(b): selecting the duplicates on the page (the search gathers them), then merging
    // them into a main one among them.
    const [selected, setSelected] = useState<number[]>([]);
    const [mergeTarget, setMergeTarget] = useState<string | null>(null);
    const merging = items.data.filter((c) => selected.includes(c.id));

    function handleMerge() {
        router.post(
            categoryRoutes.merge.url(),
            { target_id: mergeTarget, source_ids: merging.map((c) => c.id).filter((id) => String(id) !== mergeTarget) },
            { preserveScroll: true, onSuccess: () => (setSelected([]), setMergeTarget(null)) },
        );
    }

    function openCreate() {
        setEditing(null);
        setFormOpen(true);
    }

    function openEdit(item: ProductCategory) {
        setEditing(item);
        setFormOpen(true);
    }

    function handleToggleStatus(item: ProductCategory) {
        router.patch(toggleStatus.url(item), {}, { preserveScroll: true });
    }

    function handleDelete() {
        if (!deleting) return;
        router.delete(destroy.url(deleting), {
            preserveScroll: true,
            onSuccess: () => setDeleting(null),
            // Task 287: the dialog stays open and says why the category was not deleted.
            onError: (errors) => setDeleteError(errors.product_category),
        });
    }

    /** Task 287: a merge into the chosen category, which moves the products then deletes this one. */
    function handleMoveAndDelete() {
        if (!deleting) return;
        router.post(
            categoryRoutes.merge.url(),
            { target_id: moveTo, source_ids: [deleting.id] },
            {
                preserveScroll: true,
                onSuccess: () => (setDeleting(null), setSelected([])),
                onError: (errors) => setDeleteError(Object.values(errors)[0]),
            },
        );
    }

    const columns = useMemo<ColumnDef<ProductCategory>[]>(
        () => [
            {
                key: 'name',
                header: 'اسم الفئة',
                sortable: true,
                cell: (item) =>
                    branches ? (
                        <SelectableName id={item.id} name={item.name} selected={selected} setSelected={setSelected} />
                    ) : (
                        <span className="flex items-center gap-2 font-medium">
                            {item.name}
                            {/* The branch manager sees general and shared ones and does not own them. */}
                            {!item.canEdit && (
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
                          cell: (item: ProductCategory) => {
                              const stopped = branches.filter((b) => item.stoppedBranchIds?.includes(b.id)).map((b) => b.name);
                              return (
                                  <span>
                                      {scopeLabel(item)}
                                      {stopped.length > 0 && (
                                          <span className="text-muted-foreground block text-xs">موقوفة في: {stopped.join('، ')}</span>
                                      )}
                                  </span>
                              );
                          },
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
                        <Badge variant="outline" className="border-border bg-muted/60 text-muted-foreground gap-1.5">
                            <span className="bg-muted-foreground/50 inline-block size-1.5 rounded-full" />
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
                                onClick={() => (setDeleteError(undefined), setMoveTo(''), setDeleting(item))}
                            >
                                <Trash2 className="h-3.5 w-3.5" />
                            </Button>
                        </div>
                    ),
            },
        ],
        [branches, selected],
    );

    const [search, setSearch] = useState(filters.search ?? '');
    const [filterValues, setFilterValues] = useState<Record<string, string>>({
        status: filters.status ?? '',
        branch_id: filters.branch_id ?? '',
    });
    const query = (values: Record<string, string>) => Object.fromEntries(Object.entries(values).filter(([, v]) => v));
    const searchTimeout = useRef<ReturnType<typeof setTimeout>>(null);

    const handleSearchChange = (value: string) => {
        setSearch(value);
        if (searchTimeout.current) clearTimeout(searchTimeout.current);
        searchTimeout.current = setTimeout(() => {
            router.get(index.url(), query({ ...filterValues, search: value }), { preserveState: true, replace: true });
        }, 400);
    };

    const handleFilterChange = (key: string, val: string) => {
        const next = { ...filterValues, [key]: val };
        setFilterValues(next);
        router.get(index.url(), query({ ...next, search }), { preserveState: true, replace: true });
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
                    <h1 className="text-2xl font-bold">فئات المنتجات</h1>
                    <div className="flex flex-wrap items-center gap-2">
                        <Button variant="outline" size="sm" onClick={() => setImportOpen(true)}>
                            <Upload className="size-4" /> استيراد الكل
                        </Button>
                        <Button variant="outline" size="sm" asChild>
                            <a href={categoryRoutes.export.url({ query: query({ status: filterValues.status, search }) })}>
                                <Download className="size-4" /> تصدير الكل
                            </a>
                        </Button>
                        {branches && (
                            <Button variant="outline" size="sm" disabled={merging.length < 2} onClick={() => setMergeTarget(String(merging[0].id))}>
                                <Combine className="size-4" /> دمج المحدَّدة
                            </Button>
                        )}
                        <Button size="sm" onClick={openCreate}>
                            <Plus className="size-4" /> إضافة فئة
                        </Button>
                    </div>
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

                <DataTable rowOffset={Number(items.meta.from ?? 1) - 1} columns={columns} data={items.data} keyExtractor={(item) => item.id} />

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
                        <DialogDescription>هل أنت متأكد من حذف فئة "{deleting?.name}"؟ لا يمكن التراجع عن هذا الإجراء.</DialogDescription>
                    </DialogHeader>
                    <InputError message={deleteError} />
                    {deleteError && moveTargets && (
                        <div className="space-y-2">
                            <Label htmlFor="move-to">انقل المنتجات إلى</Label>
                            <Combobox
                                id="move-to"
                                inline
                                triggerClassName="w-full"
                                placeholder="اختر الفئة"
                                options={moveTargets
                                    .filter((c) => c.id !== deleting?.id)
                                    .map((c) => ({ value: String(c.id), label: `${c.name} — ${scopeLabel(c)}` }))}
                                value={moveTo}
                                onChange={setMoveTo}
                            />
                            <p className="text-muted-foreground text-xs">
                                تنتقل المنتجات بلا أثر على المخزون، ثم تُحذف الفئة. ويتّسع نطاق الفئة المختارة ليشمل فروع المحذوفة.
                            </p>
                        </div>
                    )}
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeleting(null)}>
                            إلغاء
                        </Button>
                        {deleteError && moveTargets ? (
                            <Button variant="destructive" disabled={!moveTo} onClick={handleMoveAndDelete}>
                                نقل المنتجات ثم الحذف
                            </Button>
                        ) : (
                            <Button variant="destructive" onClick={handleDelete}>
                                حذف
                            </Button>
                        )}
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={mergeTarget !== null} onOpenChange={(open) => !open && setMergeTarget(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>دمج الفئات</DialogTitle>
                        <DialogDescription>
                            تنتقل منتجات الفئات الأخرى إلى الفئة الرئيسية وتُحذف المكرّرة، بلا أثر على المخزون والحركات. نطاق الرئيسية يتّسع ليشمل
                            فروعها.
                        </DialogDescription>
                    </DialogHeader>
                    <Select value={mergeTarget ?? ''} onValueChange={setMergeTarget}>
                        <SelectTrigger>
                            <SelectValue placeholder="الفئة الرئيسية" />
                        </SelectTrigger>
                        <SelectContent>
                            {merging.map((c) => (
                                <SelectItem key={c.id} value={String(c.id)}>
                                    {c.name} — {scopeLabel(c)}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setMergeTarget(null)}>
                            إلغاء
                        </Button>
                        <Button onClick={handleMerge}>دمج في الرئيسية</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <ImportDialog
                open={importOpen}
                onOpenChange={setImportOpen}
                title="استيراد فئات المنتجات"
                description="ملف Excel بعمودَي الاسم والحالة. الاستيراد يضيف ويحدّث فقط — لا يحذف فئة قائمة، فقد تكون معلّقة بمنتجات."
                previewUrl={categoryRoutes.importPreview.url()}
                commitUrl={categoryRoutes.import.url()}
                templateUrl={categoryRoutes.importTemplate.url()}
                onImported={() => router.reload()}
            />

            <ProductCategoryFormModal
                key={editing?.id ?? 'create'}
                open={formOpen}
                onOpenChange={setFormOpen}
                productCategory={editing ?? undefined}
                branches={branches}
            />
        </AppLayout>
    );
}
