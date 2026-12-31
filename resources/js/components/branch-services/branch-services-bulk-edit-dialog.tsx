import branchServiceRoutes from '@/actions/App/Http/Controllers/BranchServiceController';
import BulkEditShell from '@/components/bulk-edit-shell';
import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useForm } from '@inertiajs/react';

interface Props {
    ids: number[];
    onOpenChange: (open: boolean) => void;
    onDone: () => void;
}

/** Bulk editing of the branch's services, the same way as the products'. */
export default function BranchServicesBulkEditDialog({ ids, onOpenChange, onDone }: Props) {
    const form = useForm({ action: 'price', field: 'min_selling_price', mode: 'set', amount: '' });
    const { action, field, mode, amount } = form.data;
    const isPrice = action === 'price';

    const amountLabel = !isPrice ? 'النسبة الجديدة %' : mode === 'set' ? 'السعر الجديد (ر.س)' : 'الزيادة (سالبةٌ للتخفيض)';

    return (
        <BulkEditShell url={branchServiceRoutes.bulk.url()} ids={ids} form={form} itemHeader="الخدمة" onOpenChange={onOpenChange} onDone={onDone}>
            <div className="grid gap-3 sm:grid-cols-2">
                <div className="space-y-1 sm:col-span-2">
                    <Label htmlFor="bulk_action">الإجراء</Label>
                    <Select value={action} onValueChange={(v) => form.setData('action', v)}>
                        <SelectTrigger id="bulk_action">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="price">تعديل السعر</SelectItem>
                            <SelectItem value="commission">نسبة العمولة</SelectItem>
                            <SelectItem value="discount">أقصى خصم</SelectItem>
                            <SelectItem value="activate">تفعيل الخدمة</SelectItem>
                            <SelectItem value="deactivate">إيقاف الخدمة</SelectItem>
                        </SelectContent>
                    </Select>
                    <InputError message={form.errors.action} />
                </div>

                {isPrice && (
                    <>
                        <Select value={field} onValueChange={(v) => form.setData('field', v)}>
                            <SelectTrigger aria-label="السعر المراد تعديله">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="min_selling_price">أقل سعر</SelectItem>
                                <SelectItem value="max_selling_price">أعلى سعر</SelectItem>
                                <SelectItem value="price_per_sqm">سعر المتر</SelectItem>
                            </SelectContent>
                        </Select>
                        <Select value={mode} onValueChange={(v) => form.setData('mode', v)}>
                            <SelectTrigger aria-label="طريقة التعديل">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="set">تحديد سعر جديد</SelectItem>
                                <SelectItem value="percent">زيادة بنسبة مئوية (%)</SelectItem>
                                <SelectItem value="fixed">زيادة بمبلغ ثابت</SelectItem>
                            </SelectContent>
                        </Select>
                    </>
                )}

                {(isPrice || action === 'commission' || action === 'discount') && (
                    <div className="space-y-1 sm:col-span-2">
                        <Label htmlFor="bulk_amount">{amountLabel}</Label>
                        <Input
                            id="bulk_amount"
                            type="number"
                            step="0.01"
                            dir="ltr"
                            value={amount}
                            onChange={(e) => form.setData('amount', e.target.value)}
                        />
                        {isPrice && (
                            <p className="text-muted-foreground text-xs">
                                {field === 'price_per_sqm'
                                    ? 'يسري على الخدمات المسعّرة بالمتر فقط، ولا يغيّر شرائح الكميات.'
                                    : mode === 'set'
                                      ? 'صفر = السعر مفتوح.'
                                      : 'الخدمات ذات السعر المفتوح لا تتغيّر.'}
                            </p>
                        )}
                        <InputError message={form.errors.amount} />
                    </div>
                )}
            </div>
        </BulkEditShell>
    );
}
