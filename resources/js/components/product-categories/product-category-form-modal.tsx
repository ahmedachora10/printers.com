import { store, update } from '@/actions/App/Http/Controllers/ProductCategoryController';
import { BranchScopeField, scopeIds, scopeValue } from '@/components/branch-scope-field';
import { FilterMultiSelect } from '@/components/reports/filter-fields';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { type ProductCategory } from '@/types/product-category';
import { useForm } from '@inertiajs/react';
import { useEffect } from 'react';
import InputError from '../input-error';

interface Props {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    productCategory?: ProductCategory;
    /** For the super admin alone: one branch or several, or none, making it general (Task 237). */
    branches?: { id: number; name: string }[] | null;
}

export default function ProductCategoryFormModal({ open, onOpenChange, productCategory, branches }: Props) {
    const isEdit = !!productCategory;

    const { data, setData, post, put, processing, errors, reset, transform } = useForm({
        name: productCategory?.name ?? '',
        is_active: productCategory?.isActive ?? true,
        branch_ids: scopeValue(productCategory),
        stopped_branch_ids: productCategory?.stoppedBranchIds?.join(',') ?? '',
    });

    // Task 262(b): stopping per branch, in editing only, and for the super admin alone (branches).
    const stopsField = isEdit && !!branches;
    transform((d) => ({
        ...d,
        branch_ids: scopeIds(d.branch_ids, branches),
        stopped_branch_ids: stopsField ? scopeIds(d.stopped_branch_ids, branches) : undefined,
    }));

    useEffect(() => {
        if (productCategory) {
            setData({
                name: productCategory.name ?? '',
                is_active: productCategory.isActive ?? true,
                branch_ids: scopeValue(productCategory),
                stopped_branch_ids: productCategory.stoppedBranchIds?.join(',') ?? '',
            });
        } else {
            reset();
        }
    }, [productCategory, open]);

    function handleSubmit(e: React.FormEvent) {
        e.preventDefault();

        if (isEdit) {
            put(update.url(productCategory), {
                preserveScroll: true,
                onSuccess: () => {
                    onOpenChange(false);
                    reset();
                },
            });
        } else {
            post(store.url(), {
                preserveScroll: true,
                onSuccess: () => {
                    onOpenChange(false);
                    reset();
                },
            });
        }
    }

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>{isEdit ? 'تعديل فئة منتج' : 'إضافة فئة منتج'}</DialogTitle>
                </DialogHeader>

                <form id="product-category-form" onSubmit={handleSubmit} className="space-y-4 py-2">
                    {branches && (
                        <BranchScopeField
                            value={data.branch_ids}
                            onChange={(val) => setData('branch_ids', val)}
                            branches={branches}
                            error={errors.branch_ids}
                        />
                    )}

                    <div className="space-y-1">
                        <Label htmlFor="pc-name">اسم الفئة</Label>
                        <Input
                            id="pc-name"
                            value={data.name}
                            onChange={(e) => setData('name', e.target.value)}
                            placeholder="أدخل اسم الفئة"
                            autoFocus
                        />
                        <InputError message={errors.name} />
                    </div>

                    {stopsField && (
                        <div className="space-y-1">
                            <FilterMultiSelect
                                label="موقوفة في الفروع"
                                value={data.stopped_branch_ids}
                                onChange={(val) => setData('stopped_branch_ids', val)}
                                options={branches
                                    .filter((b) => !data.branch_ids || data.branch_ids.split(',').includes(String(b.id)))
                                    .map((b) => ({ value: b.id.toString(), label: b.name }))}
                                allLabel="لا شيء — نشطة في كل فروعها"
                                searchPlaceholder="ابحث عن فرع..."
                            />
                            <p className="text-muted-foreground text-xs">
                                لا تظهر عند إضافة منتج جديد في الفرع الموقوفة فيه، والمنتجات القديمة تبقى عليها.
                            </p>
                            <InputError message={errors.stopped_branch_ids} />
                        </div>
                    )}

                    <div className="flex items-center gap-2">
                        <Checkbox id="pc-is-active" checked={data.is_active} onCheckedChange={(checked) => setData('is_active', checked === true)} />
                        <Label htmlFor="pc-is-active" className="cursor-pointer">
                            نشطة
                        </Label>
                    </div>
                </form>

                <DialogFooter>
                    <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={processing}>
                        إلغاء
                    </Button>
                    <Button type="submit" form="product-category-form" disabled={processing}>
                        {processing ? 'جاري الحفظ...' : isEdit ? 'حفظ التعديلات' : 'إضافة'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
