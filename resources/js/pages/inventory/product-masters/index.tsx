import { TablePagination } from '@/components/data-table';
import InputError from '@/components/input-error';
import MasterBranchesModal from '@/components/product-masters/master-branches-modal';
import MasterBulkLinkDialog from '@/components/product-masters/master-bulk-link-dialog';
import MasterEditModal from '@/components/product-masters/master-edit-modal';
import MasterVariantsModal from '@/components/product-masters/master-variants-modal';
import ProductFormModal from '@/components/products/product-form-modal';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import inventory from '@/routes/inventory';
import { type BreadcrumbItem } from '@/types';
import { type Option, type ProductMaster } from '@/types/product';
import { router, usePage } from '@inertiajs/react';
import { Building2, Layers, Pencil, Plus, Trash2 } from 'lucide-react';
import { useRef, useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'المستودع', href: inventory.products.index().url },
    { title: 'البطاقات الرئيسية', href: inventory.productMasters.index().url },
];

interface Props {
    masters: { data: ProductMaster[]; meta: Record<string, unknown> };
    categories: Option[];
    units: Option[];
    /** The super admin alone — null for a branch manager. */
    branches: Option[] | null;
    /** Every card matching the search on all pages, variants included — for "select all". */
    allIds: number[];
    myBranchId: number | null;
    canEdit: boolean;
    filters: { search?: string; category_id?: string };
}

/**
 * Each product's master card — shared between branches (client answers, 10 December). The super
 * admin edits its data and links it to branches; a branch manager creates a card (linked to their
 * branch) and sees their branch's cards alone (Task 302).
 */
export default function ProductMastersIndex({ masters, categories, units, branches, allIds, myBranchId, canEdit, filters }: Props) {
    const [creating, setCreating] = useState(false);
    const [editing, setEditing] = useState<ProductMaster | null>(null);
    // By id, not by object: editing a branch's row or unlinking it brings the card back from the
    // server while the dialog is open.
    const [linkingId, setLinkingId] = useState<number | null>(null);
    const linking = masters.data.flatMap((m) => [m, ...(m.variants ?? [])]).find((m) => m.id === linkingId);
    const [variantsOf, setVariantsOf] = useState<ProductMaster | null>(null);
    const [search, setSearch] = useState(filters.search ?? '');
    // Task 263: deletion is refused for a card that was sold or bought — so the dialog shows the
    // reason and "stop in all branches".
    const [deleting, setDeleting] = useState<ProductMaster | null>(null);
    const deleteError = usePage().props.errors.productMaster;
    const closeDeleting = { onSuccess: () => setDeleting(null), preserveScroll: true };
    // Bulk linking: the selection stays across pages and searches.
    const [selected, setSelected] = useState<number[]>([]);
    const [bulkLinking, setBulkLinking] = useState(false);
    const allSelected = allIds.length > 0 && allIds.every((id) => selected.includes(id));
    const toggle = (ids: number[], on: boolean) =>
        setSelected((prev) => (on ? [...new Set([...prev, ...ids])] : prev.filter((id) => !ids.includes(id))));
    const timer = useRef<ReturnType<typeof setTimeout>>(null);

    function onSearch(value: string) {
        setSearch(value);
        if (timer.current) clearTimeout(timer.current);
        timer.current = setTimeout(
            () => router.get(inventory.productMasters.index().url, value ? { search: value } : {}, { preserveState: true, replace: true }),
            400,
        );
    }

    const branchesCell = (master: ProductMaster) =>
        myBranchId === null ? (
            <span className="text-muted-foreground text-sm">{master.branches.length ? `${master.branches.length} فرع` : 'غير مربوط'}</span>
        ) : master.branches.some((row) => row.branchId === myBranchId) ? (
            <Badge variant="outline" className="border-green-200 bg-green-50 text-green-700">
                في فرعي
            </Badge>
        ) : (
            <span className="text-muted-foreground text-sm">ليس في فرعي</span>
        );

    const row = (master: ProductMaster, isVariant = false) => (
        <TableRow key={master.id} className={isVariant ? 'bg-muted/20' : undefined}>
            {branches && (
                <TableCell className="w-10">
                    <Checkbox
                        aria-label={`تحديد ${master.name}`}
                        checked={selected.includes(master.id)}
                        onCheckedChange={(c) => toggle([master.id], c === true)}
                    />
                </TableCell>
            )}
            <TableCell>
                <div className={`flex items-center gap-2 ${isVariant ? 'ps-8' : ''}`}>
                    {!isVariant &&
                        (master.images?.[0] ? (
                            <img src={master.images[0].url} alt="" className="size-9 rounded border object-cover" />
                        ) : (
                            <span className="bg-muted size-9 rounded border" />
                        ))}
                    <span className={isVariant ? 'text-sm' : 'font-medium'}>{master.name}</span>
                </div>
            </TableCell>
            <TableCell>
                <span className="text-muted-foreground font-mono text-xs tracking-widest">{master.sku}</span>
            </TableCell>
            <TableCell>{master.categoryName ?? '—'}</TableCell>
            <TableCell>{master.unitName ?? '—'}</TableCell>
            <TableCell>{branchesCell(master)}</TableCell>
            <TableCell>
                <div className="flex justify-end gap-2">
                    <Button variant="outline" size="sm" title="الفروع" onClick={() => setLinkingId(master.id)}>
                        <Building2 className="h-3.5 w-3.5" />
                    </Button>
                    {canEdit && !isVariant && (
                        <Button variant="outline" size="sm" title="المتغيّرات (لون/مقاس)" onClick={() => setVariantsOf(master)}>
                            <Layers className="h-3.5 w-3.5" />
                        </Button>
                    )}
                    {canEdit && (
                        <Button variant="outline" size="sm" title="تعديل البطاقة" onClick={() => setEditing(master)}>
                            <Pencil className="h-3.5 w-3.5" />
                        </Button>
                    )}
                    {canEdit && (
                        <Button variant="outline" size="sm" title="حذف البطاقة" onClick={() => setDeleting(master)}>
                            <Trash2 className="h-3.5 w-3.5" />
                        </Button>
                    )}
                </div>
            </TableCell>
        </TableRow>
    );

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="p-6">
                <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold">البطاقات الرئيسية</h1>
                        <p className="text-muted-foreground text-sm">بيانات المنتج المشتركة بين الفروع — والسعر والحد الأدنى والتفعيل لكل فرع.</p>
                    </div>
                    <Button size="sm" onClick={() => setCreating(true)}>
                        <Plus className="size-4" /> إضافة منتج
                    </Button>
                </div>

                <Input
                    className="mb-4 max-w-sm"
                    placeholder="بحث بالاسم أو الرمز أو الباركود..."
                    value={search}
                    onChange={(e) => onSearch(e.target.value)}
                />

                {branches && selected.length > 0 && (
                    <div className="mb-3 flex flex-wrap items-center gap-2 rounded-lg border p-2 text-sm">
                        <span className="font-medium">محدَّد {selected.length}</span>
                        <Button size="sm" onClick={() => setBulkLinking(true)}>
                            <Building2 className="size-4" /> ربط بفروع
                        </Button>
                        <Button size="sm" variant="ghost" onClick={() => setSelected([])}>
                            إلغاء التحديد
                        </Button>
                    </div>
                )}

                <div className="rounded-lg border">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                {branches && (
                                    <TableHead className="w-10">
                                        <Checkbox
                                            aria-label="تحديد كل البطاقات في كل الصفحات"
                                            title="تحديد كل البطاقات في كل الصفحات"
                                            checked={allSelected}
                                            onCheckedChange={(c) => toggle(allIds, c === true)}
                                        />
                                    </TableHead>
                                )}
                                <TableHead>المنتج</TableHead>
                                <TableHead>SKU</TableHead>
                                <TableHead>الفئة</TableHead>
                                <TableHead>الوحدة</TableHead>
                                <TableHead>الفروع</TableHead>
                                <TableHead />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {masters.data.length === 0 && (
                                <TableRow>
                                    <TableCell colSpan={branches ? 7 : 6} className="text-muted-foreground py-8 text-center">
                                        لا توجد بطاقات
                                    </TableCell>
                                </TableRow>
                            )}
                            {masters.data.flatMap((master) => [row(master), ...(master.variants ?? []).map((v) => row(v, true))])}
                        </TableBody>
                    </Table>
                </div>

                <TablePagination
                    currentPage={masters.meta.current_page as number}
                    totalPages={masters.meta.last_page as number}
                    totalItems={masters.meta.total as number}
                    from={masters.meta.from as number}
                    to={masters.meta.to as number}
                    onPageChange={(page) => router.reload({ data: { page } })}
                />
            </div>

            <ProductFormModal open={creating} onOpenChange={setCreating} categories={categories} units={units} branches={branches} />
            {editing && <MasterEditModal master={editing} categories={categories} units={units} onClose={() => setEditing(null)} />}
            {linking && <MasterBranchesModal master={linking} branches={branches} onClose={() => setLinkingId(null)} />}
            {bulkLinking && branches && (
                <MasterBulkLinkDialog
                    ids={selected}
                    branches={branches}
                    onOpenChange={setBulkLinking}
                    onDone={() => {
                        setBulkLinking(false);
                        setSelected([]);
                    }}
                />
            )}
            {variantsOf && <MasterVariantsModal master={variantsOf} onClose={() => setVariantsOf(null)} />}

            <Dialog open={!!deleting} onOpenChange={(open) => !open && setDeleting(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>حذف البطاقة</DialogTitle>
                        <DialogDescription>
                            حذف "{deleting?.name}" مع متغيّراتها وصفوفها في كل الفروع، ويصبح رمزها متاحاً لمنتجٍ جديد.
                        </DialogDescription>
                    </DialogHeader>
                    <InputError message={deleteError} />
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeleting(null)}>
                            إلغاء
                        </Button>
                        {deleteError ? (
                            <Button onClick={() => deleting && router.patch(inventory.productMasters.deactivate(deleting.id).url, {}, closeDeleting)}>
                                إيقاف في كل الفروع
                            </Button>
                        ) : (
                            <Button
                                variant="destructive"
                                onClick={() => deleting && router.delete(inventory.productMasters.destroy(deleting.id).url, closeDeleting)}
                            >
                                حذف
                            </Button>
                        )}
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
