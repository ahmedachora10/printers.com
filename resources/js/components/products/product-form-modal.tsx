import { store, update } from '@/actions/App/Http/Controllers/ProductController';
import { scopeIds } from '@/components/branch-scope-field';
import PriceTiersField from '@/components/price-tiers-field';
import { FilterMultiSelect } from '@/components/reports/filter-fields';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { type ServicePricingType } from '@/types/branch-service';
import { type Product } from '@/types/product';
import { type ProductUnit } from '@/types/product-unit';
import { useForm } from '@inertiajs/react';
import { useEffect } from 'react';
import InputError from '../input-error';

interface Category {
    id: number;
    name: string;
}

interface Props {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    product?: Product;
    categories: Category[];
    units: ProductUnit[];
    /** السوبر أدمن وحده: يُنشأ المنتج في كل فرعٍ مختار. null لمدير الفرع. */
    branches?: { id: number; name: string }[] | null;
    /** البيانات الأساسية مشتركة بين الفروع يعدّلها مدير النظام وحده — مدير الفرع يعدّل سعر فرعه وحدّه وتفعيله. */
    lockShared?: boolean;
}

export default function ProductFormModal({ open, onOpenChange, product, categories, units, branches, lockShared = false }: Props) {
    const isEdit = !!product;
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

    const meter = data.pricing_type === 'linear' ? 'متر طولي' : 'متر مربع';
    const meterShort = data.pricing_type === 'linear' ? 'م' : 'م²';
    const stockUnit = data.pricing_type === 'unit' ? (units.find((u) => u.id.toString() === data.unit_id)?.name ?? 'وحدة') : meter;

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
            <DialogContent className="sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>{isEdit ? 'تعديل منتج' : 'إضافة منتج'}</DialogTitle>
                </DialogHeader>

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

                    <div className="grid grid-cols-2 gap-4">
                        <div className="space-y-1">
                            <Label htmlFor="prod-sku">رمز SKU</Label>
                            <Input
                                id="prod-sku"
                                disabled={sharedLocked}
                                value={data.sku}
                                onChange={(e) => setData('sku', e.target.value.toUpperCase())}
                                placeholder="تلقائي إذا تُرك فارغاً"
                                dir="ltr"
                                className="font-mono tracking-widest uppercase"
                            />
                            <InputError message={errors.sku} />
                        </div>

                        <div className="space-y-1">
                            <Label htmlFor="prod-barcode">الباركود</Label>
                            <Input
                                id="prod-barcode"
                                disabled={sharedLocked}
                                value={data.barcode}
                                onChange={(e) => setData('barcode', e.target.value)}
                                placeholder="اختياري"
                                dir="ltr"
                                className="font-mono"
                            />
                            <InputError message={errors.barcode} />
                        </div>
                    </div>

                    <div className="space-y-1">
                        <Label htmlFor="prod-name">اسم المنتج</Label>
                        <Input
                            id="prod-name"
                            disabled={sharedLocked}
                            value={data.name}
                            onChange={(e) => setData('name', e.target.value)}
                            placeholder="أدخل اسم المنتج"
                            autoFocus
                        />
                        <InputError message={errors.name} />
                    </div>

                    <div className="grid grid-cols-2 gap-4">
                        <div className="space-y-1">
                            <Label htmlFor="prod-category">الفئة</Label>
                            <Select disabled={sharedLocked} value={data.category_id} onValueChange={(val) => setData('category_id', val)}>
                                <SelectTrigger id="prod-category">
                                    <SelectValue placeholder="اختر الفئة" />
                                </SelectTrigger>
                                <SelectContent>
                                    {categories.map((c) => (
                                        <SelectItem key={c.id} value={c.id.toString()}>
                                            {c.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={errors.category_id} />
                        </div>

                        <div className="space-y-1">
                            <Label htmlFor="prod-unit">وحدة القياس</Label>
                            <Select disabled={sharedLocked} value={data.unit_id} onValueChange={(val) => setData('unit_id', val)}>
                                <SelectTrigger id="prod-unit">
                                    <SelectValue placeholder="اختر الوحدة" />
                                </SelectTrigger>
                                <SelectContent>
                                    {units.map((u) => (
                                        <SelectItem key={u.id} value={u.id.toString()}>
                                            {u.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={errors.unit_id} />
                        </div>
                    </div>

                    {/* تاسك 51: منتج يُباع بالمتر — نقطة البيع تطلب مقاسه وتخصم
                        المتر (المربع أو الطولي) من المخزون بدل القطعة. */}
                    <div className="bg-muted/40 grid grid-cols-2 gap-4 rounded-lg border p-3">
                        <div className="space-y-1">
                            <Label htmlFor="prod-pricing-type">طريقة البيع</Label>
                            <Select
                                disabled={sharedLocked}
                                value={data.pricing_type}
                                onValueChange={(val) => setData('pricing_type', val as ServicePricingType)}
                            >
                                <SelectTrigger id="prod-pricing-type">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="unit">بالقطعة</SelectItem>
                                    <SelectItem value="sqm">بالمتر المربع</SelectItem>
                                    <SelectItem value="linear">بالمتر الطولي</SelectItem>
                                </SelectContent>
                            </Select>
                            <InputError message={errors.pricing_type} />
                        </div>
                        <p className="text-muted-foreground self-end text-xs">
                            {data.pricing_type === 'unit'
                                ? 'الكمية تُباع وتُخصم من المخزون بالقطعة.'
                                : `سعر البيع والتكلفة يصيران لكل ${meter}، ونقطة البيع تطلب ${data.pricing_type === 'sqm' ? 'العرض والطول' : 'الطول'} وعدد القطع وتخصم الناتج من المخزون.`}
                        </p>
                    </div>

                    {/* وحدة شراء واحدة بمعامل — أمر الشراء يُكتب بها ويدخل المخزون بوحدة المنتج. */}
                    <div className="grid grid-cols-2 gap-4">
                        <div className="space-y-1">
                            <Label htmlFor="prod-purchase-unit">وحدة الشراء (اختياري)</Label>
                            <Select
                                disabled={sharedLocked}
                                value={data.purchase_unit_id || 'none'}
                                onValueChange={(val) => setData('purchase_unit_id', val === 'none' ? '' : val)}
                            >
                                <SelectTrigger id="prod-purchase-unit">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="none">نفس وحدة البيع</SelectItem>
                                    {units.map((u) => (
                                        <SelectItem key={u.id} value={u.id.toString()}>
                                            {u.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={errors.purchase_unit_id} />
                        </div>
                        {data.purchase_unit_id && (
                            <div className="space-y-1">
                                <Label htmlFor="prod-purchase-factor">
                                    كم {stockUnit} في الـ{units.find((u) => u.id.toString() === data.purchase_unit_id)?.name}؟
                                </Label>
                                <Input
                                    id="prod-purchase-factor"
                                    disabled={sharedLocked}
                                    type="number"
                                    min="0"
                                    step="0.0001"
                                    value={data.purchase_unit_factor}
                                    onChange={(e) => setData('purchase_unit_factor', e.target.value)}
                                    placeholder="12"
                                    dir="ltr"
                                />
                                <InputError message={errors.purchase_unit_factor} />
                            </div>
                        )}
                    </div>

                    <div className="grid grid-cols-2 gap-4">
                        <div className="space-y-1">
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
                        </div>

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

                    {/* تاسك 241: شرائح السعر حسب الكمية — اقتراحٌ للمحاسب لا قيد. */}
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
