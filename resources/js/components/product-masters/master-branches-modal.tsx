import InputError from '@/components/input-error';
import { FilterMultiSelect } from '@/components/reports/filter-fields';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatCurrency, formatQty } from '@/lib/utils';
import productMasters from '@/routes/inventory/product-masters';
import { type ProductMaster } from '@/types/product';
import { useForm } from '@inertiajs/react';

interface Props {
    master: ProductMaster;
    /** مدير النظام: الفروع ليختار منها. null لمدير الفرع — يُربط فرعه وحده. */
    branches: { id: number; name: string }[] | null;
    onClose: () => void;
}

/** فروع البطاقة: صفّ كل فرعٍ مربوط، وربط فروعٍ جديدة بسعرها وتكلفتها وحدّها الأدنى. */
export default function MasterBranchesModal({ master, branches, onClose }: Props) {
    const unlinked = branches?.filter((b) => !master.branches.some((row) => row.branchId === b.id)) ?? [];
    const canLink = branches ? unlinked.length > 0 : master.branches.length === 0;

    const form = useForm({ branch_ids: '', cost_price: '', selling_price: '', min_stock_level: '0', is_active: true as boolean });
    form.transform((d) => ({ ...d, branch_ids: branches ? (d.branch_ids ? d.branch_ids.split(',') : []) : undefined }));

    function submit(e: React.FormEvent) {
        e.preventDefault();
        form.post(productMasters.link(master.id).url, { preserveScroll: true, onSuccess: onClose });
    }

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>فروع «{master.name}»</DialogTitle>
                </DialogHeader>

                {master.branches.length > 0 ? (
                    <table className="w-full text-sm">
                        <thead className="text-muted-foreground text-xs">
                            <tr>
                                <th className="py-1 text-start">الفرع</th>
                                <th className="text-start">سعر البيع</th>
                                <th className="text-start">التكلفة</th>
                                <th className="text-start">الحد الأدنى</th>
                                <th className="text-start">الرصيد</th>
                                <th className="text-start">الحالة</th>
                            </tr>
                        </thead>
                        <tbody>
                            {master.branches.map((row) => (
                                <tr key={row.productId} className="border-t">
                                    <td className="py-1.5">{row.branchName}</td>
                                    <td>
                                        <span dir="ltr" className="tabular-nums">
                                            {formatCurrency(row.sellingPrice)}
                                        </span>
                                    </td>
                                    <td>
                                        <span dir="ltr" className="tabular-nums">
                                            {formatCurrency(row.costPrice)}
                                        </span>
                                    </td>
                                    <td>{formatQty(row.minStockLevel)}</td>
                                    <td>{formatQty(row.currentStock)}</td>
                                    <td>{row.isActive ? 'نشط' : 'موقوف'}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                ) : (
                    <p className="text-muted-foreground text-sm">غير مربوط بأي فرع بعد.</p>
                )}
                <p className="text-muted-foreground text-xs">سعر كل فرعٍ وحدّه الأدنى وتفعيله تُعدَّل من شاشة المنتجات في الفرع.</p>

                {canLink && (
                    <form onSubmit={submit} className="space-y-3 rounded-lg border p-3">
                        <p className="text-sm font-medium">{branches ? 'ربط بفروع أخرى' : 'ربط بفرعي'}</p>
                        {branches && (
                            <div className="space-y-1">
                                <FilterMultiSelect
                                    label="الفروع"
                                    value={form.data.branch_ids}
                                    onChange={(v) => form.setData('branch_ids', v)}
                                    options={unlinked.map((b) => ({ value: String(b.id), label: b.name }))}
                                    allLabel="اختر فرعاً أو أكثر"
                                />
                                <InputError message={form.errors.branch_ids} />
                            </div>
                        )}
                        <div className="grid grid-cols-3 gap-3">
                            <div className="space-y-1">
                                <Label>سعر البيع</Label>
                                <Input
                                    type="number"
                                    min="0"
                                    step="0.01"
                                    dir="ltr"
                                    value={form.data.selling_price}
                                    onChange={(e) => form.setData('selling_price', e.target.value)}
                                />
                                <InputError message={form.errors.selling_price} />
                            </div>
                            <div className="space-y-1">
                                <Label>التكلفة</Label>
                                <Input
                                    type="number"
                                    min="0"
                                    step="0.01"
                                    dir="ltr"
                                    value={form.data.cost_price}
                                    onChange={(e) => form.setData('cost_price', e.target.value)}
                                />
                                <InputError message={form.errors.cost_price} />
                            </div>
                            <div className="space-y-1">
                                <Label>الحد الأدنى</Label>
                                <Input
                                    type="number"
                                    min="0"
                                    step="0.01"
                                    dir="ltr"
                                    value={form.data.min_stock_level}
                                    onChange={(e) => form.setData('min_stock_level', e.target.value)}
                                />
                            </div>
                        </div>
                        <div className="flex items-center justify-between">
                            <label className="flex items-center gap-2 text-sm">
                                <Checkbox checked={form.data.is_active} onCheckedChange={(c) => form.setData('is_active', c === true)} /> نشط
                            </label>
                            <Button type="submit" size="sm" disabled={form.processing}>
                                ربط
                            </Button>
                        </div>
                        {/* «موجودٌ في هذا الفرع» يأتي على مفتاح name من Product::creating. */}
                        <InputError message={(form.errors as Record<string, string>).name} />
                    </form>
                )}
            </DialogContent>
        </Dialog>
    );
}
