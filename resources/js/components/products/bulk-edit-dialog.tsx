import productRoutes from '@/actions/App/Http/Controllers/ProductController';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { postJson, UploadError } from '@/lib/upload';
import { useForm } from '@inertiajs/react';
import { useState } from 'react';

interface Option {
    id: number;
    name: string;
}

interface PreviewRow {
    name: string;
    branch: string;
    before: string;
    after: string;
}

interface Props {
    ids: number[];
    onOpenChange: (open: boolean) => void;
    onDone: () => void;
    categories: Option[];
    /** For the super admin alone — opens the category and branch linking (the card's shared fields). */
    branches: Option[] | null;
}

/** Task 273: bulk editing — preview the changes row by row, then approve. */
export default function BulkEditDialog({ ids, onOpenChange, onDone, categories, branches }: Props) {
    const form = useForm({
        action: 'price',
        category_id: '',
        field: 'selling_price',
        mode: 'percent',
        amount: '',
        min_stock_level: '',
        commission_pct: '',
        branch_ids: [] as number[],
    });
    const [rows, setRows] = useState<PreviewRow[] | null>(null);
    const set = (key: keyof typeof form.data, value: string | number[]) => (setRows(null), form.setData(key, value as never));

    async function preview() {
        try {
            form.clearErrors();
            setRows((await postJson<{ rows: PreviewRow[] }>(productRoutes.bulk.url(), { ...form.data, ids, preview: true })).rows);
        } catch (e) {
            if (!(e instanceof UploadError)) throw e;
            // 422: the first message for each field; anything else (403…) under the action field.
            const errors = Object.keys(e.errors).length
                ? Object.fromEntries(Object.entries(e.errors).map(([k, v]) => [k, v[0]]))
                : { action: e.message };
            form.setError(errors as Record<keyof typeof form.data, string>);
        }
    }

    function apply() {
        form.transform((data) => ({ ...data, ids }));
        form.post(productRoutes.bulk.url(), { preserveScroll: true, onSuccess: onDone });
    }

    return (
        <Dialog open onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>تعديل جماعي — {ids.length} صفّاً</DialogTitle>
                </DialogHeader>

                <div className="grid gap-3 sm:grid-cols-2">
                    <div className="space-y-1 sm:col-span-2">
                        <Label>الإجراء</Label>
                        <Select value={form.data.action} onValueChange={(v) => set('action', v)}>
                            <SelectTrigger>
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="price">تعديل السعر</SelectItem>
                                <SelectItem value="min_stock">الحد الأدنى للمخزون</SelectItem>
                                <SelectItem value="pos_enable">تفعيل البيع في نقطة البيع</SelectItem>
                                <SelectItem value="pos_disable">إيقاف البيع في نقطة البيع</SelectItem>
                                <SelectItem value="activate">تفعيل المنتج</SelectItem>
                                <SelectItem value="deactivate">إيقاف المنتج</SelectItem>
                                {branches && <SelectItem value="category">تغيير الفئة</SelectItem>}
                                {branches && <SelectItem value="branches">ربط بفروع إضافية</SelectItem>}
                            </SelectContent>
                        </Select>
                        <InputError message={form.errors.action} />
                    </div>

                    {form.data.action === 'price' && (
                        <>
                            <Select value={form.data.field} onValueChange={(v) => set('field', v)}>
                                <SelectTrigger>
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="selling_price">سعر البيع</SelectItem>
                                    <SelectItem value="cost_price">سعر التكلفة</SelectItem>
                                </SelectContent>
                            </Select>
                            <Select value={form.data.mode} onValueChange={(v) => set('mode', v)}>
                                <SelectTrigger>
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="percent">بنسبة مئوية (%)</SelectItem>
                                    <SelectItem value="fixed">بمبلغ ثابت</SelectItem>
                                </SelectContent>
                            </Select>
                            <div className="space-y-1 sm:col-span-2">
                                <Label>الزيادة (سالبةٌ للتخفيض)</Label>
                                <Input type="number" step="0.01" value={form.data.amount} onChange={(e) => set('amount', e.target.value)} />
                                <InputError message={form.errors.amount} />
                            </div>
                        </>
                    )}

                    {form.data.action === 'min_stock' && (
                        <div className="space-y-1 sm:col-span-2">
                            <Label>الحد الأدنى</Label>
                            <Input
                                type="number"
                                min="0"
                                step="0.01"
                                value={form.data.min_stock_level}
                                onChange={(e) => set('min_stock_level', e.target.value)}
                            />
                            <InputError message={form.errors.min_stock_level} />
                        </div>
                    )}

                    {form.data.action === 'pos_enable' && (
                        <div className="space-y-1 sm:col-span-2">
                            <Label htmlFor="bulk_commission_pct">نسبة عمولة الموظفين %</Label>
                            <Input
                                id="bulk_commission_pct"
                                type="number"
                                min="0"
                                max="100"
                                step="0.01"
                                value={form.data.commission_pct}
                                onChange={(e) => set('commission_pct', e.target.value)}
                                placeholder="فارغ = عمولة كل موظف الأساسية"
                            />
                            <InputError message={form.errors.commission_pct} />
                        </div>
                    )}

                    {form.data.action === 'category' && (
                        <div className="space-y-1 sm:col-span-2">
                            <Label>الفئة (تسري على البطاقة في كل فروعها)</Label>
                            <Select value={form.data.category_id} onValueChange={(v) => set('category_id', v)}>
                                <SelectTrigger>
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
                            <InputError message={form.errors.category_id} />
                        </div>
                    )}

                    {form.data.action === 'branches' && branches && (
                        <div className="space-y-2 sm:col-span-2">
                            <Label>الفروع (بسعر الصفّ المحدَّد وحدّه)</Label>
                            <div className="grid grid-cols-2 gap-2">
                                {branches.map((b) => (
                                    <label key={b.id} className="flex items-center gap-2 text-sm">
                                        <Checkbox
                                            checked={form.data.branch_ids.includes(b.id)}
                                            onCheckedChange={(on) =>
                                                set(
                                                    'branch_ids',
                                                    on ? [...form.data.branch_ids, b.id] : form.data.branch_ids.filter((id) => id !== b.id),
                                                )
                                            }
                                        />
                                        {b.name}
                                    </label>
                                ))}
                            </div>
                            <InputError message={form.errors.branch_ids} />
                        </div>
                    )}
                </div>

                {rows && (
                    <table className="w-full text-sm">
                        <thead className="text-muted-foreground text-xs">
                            <tr>
                                <th className="py-1 text-start">المنتج</th>
                                <th className="text-start">الفرع</th>
                                <th className="text-start">قبل</th>
                                <th className="text-start">بعد</th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((r, i) => (
                                <tr key={i} className="border-t">
                                    <td className="py-1">{r.name}</td>
                                    <td>{r.branch}</td>
                                    <td className="text-muted-foreground">{r.before}</td>
                                    <td className="font-medium">{r.after}</td>
                                </tr>
                            ))}
                            {!rows.length && (
                                <tr>
                                    <td colSpan={4} className="text-muted-foreground py-2">
                                        لا تغيير.
                                    </td>
                                </tr>
                            )}
                        </tbody>
                    </table>
                )}

                <DialogFooter>
                    <Button variant="outline" onClick={() => onOpenChange(false)}>
                        إلغاء
                    </Button>
                    {rows?.length ? (
                        <Button onClick={apply} disabled={form.processing}>
                            اعتماد التعديل
                        </Button>
                    ) : (
                        <Button onClick={preview}>معاينة</Button>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
