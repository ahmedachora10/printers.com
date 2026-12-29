import { store, update } from '@/actions/App/Http/Controllers/ProductController';
import { scopeIds } from '@/components/branch-scope-field';
import PriceTiersField from '@/components/price-tiers-field';
import { MasterBranchesPanel } from '@/components/product-masters/master-branches-modal';
import ProductSharedFields from '@/components/products/product-shared-fields';
import { FilterMultiSelect } from '@/components/reports/filter-fields';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { type ServicePricingType } from '@/types/branch-service';
import { type Option, type Product, type ProductMaster } from '@/types/product';
import { type ProductUnit } from '@/types/product-unit';
import { router, useForm, usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import InputError from '../input-error';

interface Props {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    product?: Product;
    /**
     * branchIds: the category's branches, empty = general — sent by activeOptionsFor for the super
     * admin (Task 262).
     */
    categories: (Option & { branchIds?: number[]; stoppedBranchIds?: number[] })[];
    units: ProductUnit[];
    /**
     * The super admin alone: the product is created in every chosen branch. null for a branch
     * manager.
     */
    branches?: { id: number; name: string }[] | null;
    /**
     * The core data is shared between branches and edited by the super admin alone — a branch
     * manager edits their branch's price, minimum and active state.
     */
    lockShared?: boolean;
    /** Task 312: hidden from a products manager who may not see costs. */
    showCost?: boolean;
}

export default function ProductFormModal({ open, onOpenChange, product, categories, units, branches, lockShared = false, showCost = true }: Props) {
    const isEdit = !!product;
    // Task 261: the branches of the edited product's card — loaded on opening (?master=).
    const { masterBranches } = usePage<{ masterBranches?: ProductMaster | null }>().props;
    const master = product && masterBranches?.id === product.productMasterId ? masterBranches : null;

    // The super admin alone: a branch manager sees only their branch's row, which is this form.
    useEffect(() => {
        if (open && branches && product?.productMasterId) router.reload({ data: { master: product.productMasterId }, only: ['masterBranches'] });
    }, [open, product?.productMasterId]);
    const sharedLocked = isEdit && lockShared;
    const pickBranches = !isEdit && !!branches;

    const { data, setData, post, put, processing, errors, reset, transform } = useForm({
        branch_ids: '',
        sku: product?.sku ?? '',
        name: product?.name ?? '',
        category_id: product?.categoryId?.toString() ?? '',
        unit_id: product?.unitId?.toString() ?? '',
        pricing_type: (product?.pricingType ?? 'unit') as ServicePricingType,
        purchase_unit_id: product?.purchaseUnitId?.toString() ?? '',
        purchase_unit_factor: product?.purchaseUnitFactor?.toString() ?? '',
        cost_price: product?.costPrice?.toString() ?? '',
        selling_price: product?.sellingPrice?.toString() ?? '',
        price_tiers: product?.priceTiers ?? [],
        min_stock_level: product?.minStockLevel?.toString() ?? '0',
        barcode: product?.barcode ?? '',
        is_active: product?.isActive ?? true,
    });

    useEffect(() => {
        if (product) {
            setData({
                branch_ids: '',
                sku: product.sku ?? '',
                name: product.name ?? '',
                category_id: product.categoryId?.toString() ?? '',
                unit_id: product.unitId?.toString() ?? '',
                pricing_type: product.pricingType ?? 'unit',
                purchase_unit_id: product.purchaseUnitId?.toString() ?? '',
                purchase_unit_factor: product.purchaseUnitFactor?.toString() ?? '',
                cost_price: product.costPrice?.toString() ?? '',
                selling_price: product.sellingPrice?.toString() ?? '',
                price_tiers: product.priceTiers ?? [],
                min_stock_level: product.minStockLevel?.toString() ?? '0',
                barcode: product.barcode ?? '',
                is_active: product.isActive ?? true,
            });
        } else {
            reset();
        }
    }, [product, open]);

    transform((d) => ({
        ...d,
        branch_ids: scopeIds(d.branch_ids, pickBranches ? branches : null),
        purchase_unit_id: d.purchase_unit_id || null,
        purchase_unit_factor: d.purchase_unit_id ? d.purchase_unit_factor : null,
    }));

    // Task 262: a category every chosen branch sees (general or covering them all) — as
    // StoreProductRequest checks.
    const chosen = pickBranches ? data.branch_ids.split(',').filter(Boolean).map(Number) : [];
    // Task 262(b): and when adding, not one stopped in a chosen branch (for a branch manager the
    // server sends their own branch's stops alone).
    const categoryOptions = categories.filter(
        (c) =>
            (!c.branchIds?.length || chosen.every((id) => c.branchIds!.includes(id))) &&
            (isEdit || !c.stoppedBranchIds?.some((id) => !pickBranches || chosen.includes(id))),
    );
    useEffect(() => {
        if (data.category_id && !categoryOptions.some((c) => String(c.id) === data.category_id)) setData('category_id', '');
    }, [data.branch_ids]);

    const meterShort = data.pricing_type === 'linear' ? 'م' : 'م²';

    function handleSubmit(e: React.FormEvent) {
        e.preventDefault();

        if (isEdit) {
            put(update.url(product), {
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
            <DialogContent className={master ? 'sm:max-w-3xl' : 'sm:max-w-xl'}>
                <DialogHeader>
                    <DialogTitle>{isEdit ? 'تعديل منتج' : 'إضافة منتج'}</DialogTitle>
                </DialogHeader>

                {/* Task 303: first, as the branches come first when adding. It has its own forms, so it stays outside this one. */}
                {master && branches && (
                    <div className="space-y-3 border-b pb-4">
                        <p className="text-sm font-medium">الفروع المرتبطة</p>
                        <MasterBranchesPanel master={master} branches={branches} lockedProductId={product?.id} />
                    </div>
                )}

                <form id="product-form" onSubmit={handleSubmit} className="space-y-4 py-2">
                    {sharedLocked && (
                        <p className="text-muted-foreground bg-muted/40 rounded-md border px-3 py-2 text-xs">
                            الاسم والرمز والفئة والوحدة وطريقة البيع مشتركة بين الفروع، يعدّلها مدير النظام من «البطاقات الرئيسية».
                        </p>
                    )}
                    {pickBranches && branches && (
                        <div className="space-y-1">
                            <FilterMultiSelect
                                label="الفروع"
                                value={data.branch_ids}
                                onChange={(val) => setData('branch_ids', val)}
                                options={branches.map((b) => ({ value: b.id.toString(), label: b.name }))}
                                allLabel="اختر فرعاً أو أكثر"
                                searchPlaceholder="ابحث عن فرع..."
                            />
                            <p className="text-muted-foreground text-xs">يُنشأ المنتج في كل فرعٍ مختار بمخزونٍ مستقل.</p>
                            <InputError message={errors.branch_ids} />
                        </div>
                    )}

                    <ProductSharedFields
                        data={data}
                        setData={setData}
                        errors={errors}
                        categories={categoryOptions}
                        units={units}
                        disabled={sharedLocked}
                    />

                    <div className="grid grid-cols-2 gap-4">
                        {showCost ? (<div className="space-y-1">
                            <Label htmlFor="prod-cost">سعر التكلفة {data.pricing_type !== 'unit' ? `(ر.س / ${meterShort})` : '(ر.س)'}</Label>
                            <Input
                                id="prod-cost"
                                type="number"
                                min="0"
                                step="0.01"
                                value={data.cost_price}
                                onChange={(e) => setData('cost_price', e.target.value)}
                                placeholder="0.00"
                                dir="ltr"
                            />
                            <InputError message={errors.cost_price} />
                        </div>) : (
                            !isEdit && <p className="text-muted-foreground self-center text-xs">سعر التكلفة يُسجَّل صفراً، ويكمله مدير الفرع.</p>
                        )}

                        <div className="space-y-1">
                            <Label htmlFor="prod-selling">سعر البيع {data.pricing_type !== 'unit' ? `(ر.س / ${meterShort})` : '(ر.س)'}</Label>
                            <Input
                                id="prod-selling"
                                type="number"
                                min="0"
                                step="0.01"
                                value={data.selling_price}
                                onChange={(e) => setData('selling_price', e.target.value)}
                                placeholder="0.00"
                                dir="ltr"
                            />
                            <InputError message={errors.selling_price} />
                        </div>
                    </div>

                    {/* Task 241: price tiers by quantity — a suggestion to the accountant, not a restriction. */}
                    <PriceTiersField
                        value={data.price_tiers}
                        onChange={(next) => setData('price_tiers', next)}
                        unit={data.pricing_type !== 'unit' ? meterShort : 'قطعة'}
                        errors={errors}
                    />

                    <div className="space-y-1">
                        <Label htmlFor="prod-min-stock">الحد الأدنى للمخزون {data.pricing_type !== 'unit' && `(${meterShort})`}</Label>
                        <Input
                            id="prod-min-stock"
                            type="number"
                            min="0"
                            step="0.01"
                            value={data.min_stock_level}
                            onChange={(e) => setData('min_stock_level', e.target.value)}
                            placeholder="0"
                            dir="ltr"
                        />
                        <InputError message={errors.min_stock_level} />
                    </div>

                    <div className="flex items-center gap-2">
                        <Checkbox
                            id="prod-is-active"
                            checked={data.is_active}
                            onCheckedChange={(checked) => setData('is_active', checked === true)}
                        />
                        <Label htmlFor="prod-is-active" className="cursor-pointer">
                            نشط
                        </Label>
                    </div>
                </form>

                <DialogFooter>
                    <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={processing}>
                        إلغاء
                    </Button>
                    <Button type="submit" form="product-form" disabled={processing}>
                        {processing ? 'جاري الحفظ...' : isEdit ? 'حفظ التعديلات' : 'إضافة'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
