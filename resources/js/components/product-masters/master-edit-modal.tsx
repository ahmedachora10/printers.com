import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import productMasters from '@/routes/inventory/product-masters';
import { type ServicePricingType } from '@/types/branch-service';
import { type ProductMaster } from '@/types/product';
import { router, useForm } from '@inertiajs/react';
import { ImagePlus, Trash2 } from 'lucide-react';

interface Option {
    id: number;
    name: string;
}

interface Props {
    master: ProductMaster;
    categories: Option[];
    units: Option[];
    onClose: () => void;
}

/**
 * البيانات الأساسية المشتركة بين الفروع والصور والوصف — مدير النظام وحده.
 * الحفظ يُكتب على صفوف كل الفروع المربوطة.
 */
export default function MasterEditModal({ master, categories, units, onClose }: Props) {
    const isVariant = master.variantOfId !== null;
    const form = useForm({
        name: master.name,
        sku: master.sku,
        barcode: master.barcode ?? '',
        category_id: String(master.categoryId),
        unit_id: String(master.unitId),
        pricing_type: master.pricingType as ServicePricingType,
        purchase_unit_id: master.purchaseUnitId ? String(master.purchaseUnitId) : '',
        purchase_unit_factor: master.purchaseUnitFactor ? String(master.purchaseUnitFactor) : '',
        description: master.description ?? '',
        color: master.color ?? '',
        size: master.size ?? '',
    });

    form.transform((d) => ({
        ...d,
        purchase_unit_id: d.purchase_unit_id || null,
        purchase_unit_factor: d.purchase_unit_id ? d.purchase_unit_factor : null,
    }));

    function submit(e: React.FormEvent) {
        e.preventDefault();
        form.put(productMasters.update(master.id).url, { preserveScroll: true, onSuccess: onClose });
    }

    function upload(files: FileList | null) {
        if (!files?.length) return;
        router.post(productMasters.images.store(master.id).url, { images: Array.from(files) }, { preserveScroll: true, forceFormData: true });
    }

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>البطاقة الرئيسية — {master.name}</DialogTitle>
                </DialogHeader>

                <form id="master-form" onSubmit={submit} className="space-y-4 py-2">
                    {isVariant ? (
                        <div className="grid grid-cols-2 gap-4">
                            <div className="space-y-1">
                                <Label>اللون</Label>
                                <Input value={form.data.color} onChange={(e) => form.setData('color', e.target.value)} />
                                <InputError message={form.errors.color} />
                            </div>
                            <div className="space-y-1">
                                <Label>المقاس</Label>
                                <Input value={form.data.size} onChange={(e) => form.setData('size', e.target.value)} />
                                <InputError message={form.errors.size} />
                            </div>
                        </div>
                    ) : (
                        <div className="space-y-1">
                            <Label>اسم المنتج</Label>
                            <Input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />
                            <InputError message={form.errors.name} />
                        </div>
                    )}

                    <div className="grid grid-cols-2 gap-4">
                        <div className="space-y-1">
                            <Label>رمز SKU</Label>
                            <Input
                                value={form.data.sku}
                                onChange={(e) => form.setData('sku', e.target.value.toUpperCase())}
                                dir="ltr"
                                className="font-mono tracking-widest"
                            />
                            <InputError message={form.errors.sku} />
                        </div>
                        <div className="space-y-1">
                            <Label>الباركود</Label>
                            <Input
                                value={form.data.barcode}
                                onChange={(e) => form.setData('barcode', e.target.value)}
                                dir="ltr"
                                className="font-mono"
                            />
                            <InputError message={form.errors.barcode} />
                        </div>
                    </div>

                    {/* المتغيّر يرث الفئة والوحدة وطريقة البيع من أبيه. */}
                    {!isVariant && (
                        <>
                            <div className="grid grid-cols-3 gap-4">
                                <div className="space-y-1">
                                    <Label>الفئة</Label>
                                    <Select value={form.data.category_id} onValueChange={(v) => form.setData('category_id', v)}>
                                        <SelectTrigger>
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {categories.map((c) => (
                                                <SelectItem key={c.id} value={String(c.id)}>
                                                    {c.name}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    <InputError message={form.errors.category_id} />
                                </div>
                                <div className="space-y-1">
                                    <Label>الوحدة</Label>
                                    <Select value={form.data.unit_id} onValueChange={(v) => form.setData('unit_id', v)}>
                                        <SelectTrigger>
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {units.map((u) => (
                                                <SelectItem key={u.id} value={String(u.id)}>
                                                    {u.name}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                                <div className="space-y-1">
                                    <Label>طريقة البيع</Label>
                                    <Select
                                        value={form.data.pricing_type}
                                        onValueChange={(v) => form.setData('pricing_type', v as ServicePricingType)}
                                    >
                                        <SelectTrigger>
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="unit">بالقطعة</SelectItem>
                                            <SelectItem value="sqm">بالمتر المربع</SelectItem>
                                            <SelectItem value="linear">بالمتر الطولي</SelectItem>
                                        </SelectContent>
                                    </Select>
                                </div>
                            </div>

                            <div className="grid grid-cols-2 gap-4">
                                <div className="space-y-1">
                                    <Label>وحدة الشراء (اختياري)</Label>
                                    <Select
                                        value={form.data.purchase_unit_id || 'none'}
                                        onValueChange={(v) => form.setData('purchase_unit_id', v === 'none' ? '' : v)}
                                    >
                                        <SelectTrigger>
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="none">نفس وحدة البيع</SelectItem>
                                            {units.map((u) => (
                                                <SelectItem key={u.id} value={String(u.id)}>
                                                    {u.name}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                                {form.data.purchase_unit_id && (
                                    <div className="space-y-1">
                                        <Label>معامل التحويل</Label>
                                        <Input
                                            type="number"
                                            min="0"
                                            step="0.0001"
                                            dir="ltr"
                                            value={form.data.purchase_unit_factor}
                                            onChange={(e) => form.setData('purchase_unit_factor', e.target.value)}
                                        />
                                        <InputError message={form.errors.purchase_unit_factor} />
                                    </div>
                                )}
                            </div>
                        </>
                    )}

                    <div className="space-y-1">
                        <Label>الوصف</Label>
                        <textarea
                            className="border-input bg-background min-h-20 w-full rounded-md border px-3 py-2 text-sm"
                            value={form.data.description}
                            onChange={(e) => form.setData('description', e.target.value)}
                        />
                        <InputError message={form.errors.description} />
                    </div>
                </form>

                {!isVariant && (
                    <div className="space-y-2">
                        <Label>الصور</Label>
                        <div className="flex flex-wrap gap-2">
                            {master.images?.map((image) => (
                                <div key={image.id} className="relative">
                                    <img src={image.url} alt="" className="size-20 rounded-md border object-cover" />
                                    <button
                                        type="button"
                                        title="حذف الصورة"
                                        className="bg-background text-destructive absolute -top-2 -left-2 rounded-full border p-1"
                                        onClick={() =>
                                            router.delete(productMasters.images.destroy([master.id, image.id]).url, { preserveScroll: true })
                                        }
                                    >
                                        <Trash2 className="size-3" />
                                    </button>
                                </div>
                            ))}
                            <label className="text-muted-foreground hover:bg-muted flex size-20 cursor-pointer items-center justify-center rounded-md border border-dashed">
                                <ImagePlus className="size-5" />
                                <input type="file" accept="image/*" multiple className="hidden" onChange={(e) => upload(e.target.files)} />
                            </label>
                        </div>
                    </div>
                )}

                <DialogFooter>
                    <Button variant="outline" onClick={onClose} disabled={form.processing}>
                        إلغاء
                    </Button>
                    <Button type="submit" form="master-form" disabled={form.processing}>
                        حفظ في كل الفروع
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
