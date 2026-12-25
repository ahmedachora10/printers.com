import InputError from '@/components/input-error';
import { FilterMultiSelect } from '@/components/reports/filter-fields';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { type PriceTier } from '@/lib/invoice';
import { cn, formatCurrency, formatQty, stockTone } from '@/lib/utils';
import productMasters from '@/routes/inventory/product-masters';
import products from '@/routes/inventory/products';
import { type ProductMaster, type ProductMasterBranchRow } from '@/types/product';
import { router, useForm, usePage } from '@inertiajs/react';
import { Check, Pencil, Trash2, X } from 'lucide-react';
import { useState } from 'react';

interface PanelProps {
    master: ProductMaster;
    /**
     * The super admin: the branches to choose from. null for a branch manager — only their own
     * branch is linked.
     */
    branches: { id: number; name: string }[] | null;
    onLinked?: () => void;
    /** The product row open in the edit product dialog — edited from its form, not from here. */
    lockedProductId?: number;
}

const numberInput = { type: 'number', min: '0', step: '0.01', dir: 'ltr', className: 'h-8' } as const;

export default function MasterBranchesModal({ master, branches, onClose }: Pick<PanelProps, 'master' | 'branches'> & { onClose: () => void }) {
    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-3xl">
                <DialogHeader>
                    <DialogTitle>فروع «{master.name}»</DialogTitle>
                </DialogHeader>
                <MasterBranchesPanel master={master} branches={branches} onLinked={onClose} />
            </DialogContent>
        </Dialog>
    );
}

/**
 * The card's branches: each linked branch's row has its price, cost, minimum and active state
 * edited or is unlinked (Task 260), and new branches are linked — with a linked branch's prices if
 * wanted. The cards dialog and the edit product dialog (Task 261) both show it.
 */
export function MasterBranchesPanel({ master, branches, onLinked, lockedProductId }: PanelProps) {
    const unlinked = branches?.filter((b) => !master.branches.some((row) => row.branchId === b.id)) ?? [];
    const canLink = branches ? unlinked.length > 0 : master.branches.length === 0;

    const form = useForm({
        branch_ids: '',
        cost_price: '',
        selling_price: '',
        min_stock_level: '0',
        is_active: true as boolean,
        price_tiers: [] as PriceTier[],
    });
    form.transform((d) => ({
        ...d,
        branch_ids: branches ? (d.branch_ids ? d.branch_ids.split(',') : []) : undefined,
    }));

    const rowForm = useForm({ selling_price: '', cost_price: '', min_stock_level: '', is_active: true as boolean });
    const [editingId, setEditingId] = useState<number | null>(null);
    const [unlinkingId, setUnlinkingId] = useState<number | null>(null);
    const unlinkError = usePage().props.errors.product;
    // Task 266: the alert percentage — sent by the products and cards screens.
    const { stockWarningPct } = usePage<{ stockWarningPct: number }>().props;
    const stockCell = (row: ProductMasterBranchRow) => (
        <span className={cn('font-semibold', stockTone(row.currentStock, row.minStockLevel, stockWarningPct))}>{formatQty(row.currentStock)}</span>
    );

    const prices = (row: ProductMasterBranchRow) => ({
        selling_price: String(row.sellingPrice),
        cost_price: String(row.costPrice),
        min_stock_level: String(row.minStockLevel),
    });

    function edit(row: ProductMasterBranchRow) {
        rowForm.clearErrors();
        rowForm.setData({ ...prices(row), is_active: row.isActive });
        setEditingId(row.productId);
    }

    function unlink(row: ProductMasterBranchRow) {
        router.delete(products.destroy(row.productId).url, {
            preserveScroll: true,
            onSuccess: () => setUnlinkingId(null),
        });
    }

    function copyFrom(productId: string) {
        const row = master.branches.find((r) => r.productId === Number(productId));
        if (row) form.setData({ ...form.data, ...prices(row), price_tiers: row.priceTiers ?? [] });
    }

    function submit(e: React.FormEvent) {
        e.preventDefault();
        form.post(productMasters.link(master.id).url, { preserveScroll: true, onSuccess: () => (form.reset(), onLinked?.()) });
    }

    return (
        <>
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
                            <th />
                        </tr>
                    </thead>
                    <tbody>
                        {master.branches.map((row) =>
                            editingId === row.productId ? (
                                <tr key={row.productId} className="border-t align-top">
                                    <td className="py-1.5">{row.branchName}</td>
                                    {(['selling_price', 'cost_price', 'min_stock_level'] as const).map((field) => (
                                        <td key={field} className="py-1 pe-2">
                                            <Input
                                                {...numberInput}
                                                value={rowForm.data[field]}
                                                onChange={(e) => rowForm.setData(field, e.target.value)}
                                            />
                                            <InputError message={rowForm.errors[field]} />
                                        </td>
                                    ))}
                                    <td className="py-1">{stockCell(row)}</td>
                                    <td className="py-1">
                                        <label className="flex items-center gap-1.5">
                                            <Checkbox
                                                checked={rowForm.data.is_active}
                                                onCheckedChange={(c) => rowForm.setData('is_active', c === true)}
                                            />{' '}
                                            نشط
                                        </label>
                                    </td>
                                    <td className="py-1 text-end whitespace-nowrap">
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            title="حفظ"
                                            disabled={rowForm.processing}
                                            onClick={() =>
                                                rowForm.put(products.update(row.productId).url, {
                                                    preserveScroll: true,
                                                    onSuccess: () => setEditingId(null),
                                                })
                                            }
                                        >
                                            <Check className="h-3.5 w-3.5" />
                                        </Button>
                                        <Button size="sm" variant="ghost" title="تراجع" onClick={() => setEditingId(null)}>
                                            <X className="h-3.5 w-3.5" />
                                        </Button>
                                    </td>
                                </tr>
                            ) : (
                                <tr key={row.productId} className="border-t">
                                    <td className="py-1.5">{row.branchName}</td>
                                    <td>
                                        <span dir="ltr" className="tabular-nums">
                                            {formatCurrency(row.sellingPrice)}
                                        </span>
                                        {/* Task 274: comparing branches — the net before VAT and the profit margin on it. */}
                                        <span className="text-muted-foreground block text-xs">
                                            قبل الضريبة {formatCurrency(row.netPrice)} · هامش {row.margin === null ? '—' : `${row.margin}%`}
                                        </span>
                                    </td>
                                    <td>
                                        <span dir="ltr" className="tabular-nums">
                                            {formatCurrency(row.costPrice)}
                                        </span>
                                    </td>
                                    <td>{formatQty(row.minStockLevel)}</td>
                                    <td>{stockCell(row)}</td>
                                    <td>{row.isActive ? 'نشط' : 'موقوف'}</td>
                                    <td className="text-end whitespace-nowrap">
                                        {row.productId === lockedProductId ? (
                                            <span className="text-muted-foreground text-xs">يُعدَّل أعلاه</span>
                                        ) : unlinkingId === row.productId ? (
                                            <>
                                                <Button size="sm" variant="destructive" className="h-7" onClick={() => unlink(row)}>
                                                    إلغاء الربط
                                                </Button>
                                                <Button size="sm" variant="ghost" className="h-7" onClick={() => setUnlinkingId(null)}>
                                                    تراجع
                                                </Button>
                                            </>
                                        ) : (
                                            <>
                                                <Button size="sm" variant="ghost" title="تعديل" onClick={() => edit(row)}>
                                                    <Pencil className="h-3.5 w-3.5" />
                                                </Button>
                                                <Button
                                                    size="sm"
                                                    variant="ghost"
                                                    title="إلغاء الربط بالفرع"
                                                    onClick={() => setUnlinkingId(row.productId)}
                                                >
                                                    <Trash2 className="text-destructive h-3.5 w-3.5" />
                                                </Button>
                                            </>
                                        )}
                                    </td>
                                </tr>
                            ),
                        )}
                    </tbody>
                    {/* Task 264: the whole company's balance — the sum of the displayed branches' balances. */}
                    {master.branches.length > 1 && (
                        <tfoot className="border-t font-medium">
                            <tr>
                                <td className="py-1.5" colSpan={4}>
                                    الإجمالي
                                </td>
                                <td>{formatQty(master.branches.reduce((sum, row) => sum + row.currentStock, 0))}</td>
                                <td colSpan={2} />
                            </tr>
                        </tfoot>
                    )}
                </table>
            ) : (
                <p className="text-muted-foreground text-sm">غير مربوط بأي فرع بعد.</p>
            )}
            <InputError message={unlinkError} />
            <p className="text-muted-foreground text-xs">
                شرائح السعر تُعدَّل من «إعدادات البيع» في شاشة المنتجات. إلغاء الربط يُبقي حركات الفرع وفواتيره، ويُرفض ما دام له رصيد أو نقلٌ أو أمر
                شراء مفتوح.
            </p>

            {canLink && (
                <form onSubmit={submit} className="space-y-3 rounded-lg border p-3">
                    <div className="flex items-center justify-between gap-3">
                        <p className="text-sm font-medium">{branches ? 'ربط بفروع أخرى' : 'ربط بفرعي'}</p>
                        {master.branches.length > 0 && (
                            <Select onValueChange={copyFrom}>
                                <SelectTrigger className="h-8 w-56">
                                    <SelectValue placeholder="نسخ الأسعار من فرع…" />
                                </SelectTrigger>
                                <SelectContent>
                                    {master.branches.map((row) => (
                                        <SelectItem key={row.productId} value={String(row.productId)}>
                                            {row.branchName}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        )}
                    </div>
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
                            <Input {...numberInput} value={form.data.selling_price} onChange={(e) => form.setData('selling_price', e.target.value)} />
                            <InputError message={form.errors.selling_price} />
                        </div>
                        <div className="space-y-1">
                            <Label>التكلفة</Label>
                            <Input {...numberInput} value={form.data.cost_price} onChange={(e) => form.setData('cost_price', e.target.value)} />
                            <InputError message={form.errors.cost_price} />
                        </div>
                        <div className="space-y-1">
                            <Label>الحد الأدنى</Label>
                            <Input
                                {...numberInput}
                                value={form.data.min_stock_level}
                                onChange={(e) => form.setData('min_stock_level', e.target.value)}
                            />
                        </div>
                    </div>
                    {form.data.price_tiers.length > 0 && (
                        <p className="text-muted-foreground text-xs">+ {form.data.price_tiers.length} شرائح سعر من الفرع المنسوخ.</p>
                    )}
                    <div className="flex items-center justify-between">
                        <label className="flex items-center gap-2 text-sm">
                            <Checkbox checked={form.data.is_active} onCheckedChange={(c) => form.setData('is_active', c === true)} /> نشط
                        </label>
                        <Button type="submit" size="sm" disabled={form.processing}>
                            ربط
                        </Button>
                    </div>
                    {/* "Already exists in this branch" comes under the name key from Product::creating. */}
                    <InputError message={(form.errors as Record<string, string>).name} />
                </form>
            )}
        </>
    );
}
