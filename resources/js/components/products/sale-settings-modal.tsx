import { updateSaleSettings } from '@/actions/App/Http/Controllers/BranchServiceController';
import NoteExamplesField from '@/components/branch-services/note-examples-field';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { type Product } from '@/types/product';
import { useForm } from '@inertiajs/react';

interface Props {
    product: Product;
    onOpenChange: (open: boolean) => void;
}

/**
 * The sale settings of a product sold from the employee screen (client answers — question 4): what
 * the sale does not take from the product itself — the employee's two selling price limits, the
 * maximum discount, the note examples, and whether the cost comes off the employee's commission.
 */
export default function SaleSettingsModal({ product, onOpenChange }: Props) {
    const settings = product.saleSettings;
    const { data, setData, patch, processing, errors } = useForm({
        max_discount_pct: String(settings?.maxDiscountPct ?? 0),
        max_selling_price: settings?.maxSellingPrice?.toString() ?? '',
        min_selling_price: settings?.minSellingPrice?.toString() ?? '',
        deduct_materials: settings?.deductMaterials ?? true,
        note_examples: settings?.noteExamples ?? [],
    });

    const err = errors as Record<string, string | undefined>;
    const noteError = Object.entries(err).find(([key]) => key.startsWith('note_examples'))?.[1];

    function submit() {
        if (!product.branchServiceId) return;
        patch(updateSaleSettings.url(product.branchServiceId), {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
        });
    }

    return (
        <Dialog open onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>إعدادات البيع — {product.name}</DialogTitle>
                    <DialogDescription>تسري على البيع من شاشة الموظف. السعر والتكلفة من بيانات المنتج نفسه.</DialogDescription>
                </DialogHeader>

                <div className="grid gap-4 sm:grid-cols-3">
                    <div className="space-y-1">
                        <Label htmlFor="min_selling_price">أقل سعر</Label>
                        <Input
                            id="min_selling_price"
                            type="number"
                            min={0}
                            step="0.01"
                            placeholder="بلا حد"
                            value={data.min_selling_price}
                            onChange={(e) => setData('min_selling_price', e.target.value)}
                        />
                        <InputError message={err.min_selling_price} />
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="max_selling_price">أعلى سعر</Label>
                        <Input
                            id="max_selling_price"
                            type="number"
                            min={0}
                            step="0.01"
                            placeholder="مفتوح"
                            value={data.max_selling_price}
                            onChange={(e) => setData('max_selling_price', e.target.value)}
                        />
                        <InputError message={err.max_selling_price} />
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="max_discount_pct">أقصى خصم %</Label>
                        <Input
                            id="max_discount_pct"
                            type="number"
                            min={0}
                            max={100}
                            step="0.01"
                            value={data.max_discount_pct}
                            onChange={(e) => setData('max_discount_pct', e.target.value)}
                        />
                        <InputError message={err.max_discount_pct} />
                    </div>
                </div>

                <label className="flex cursor-pointer items-start gap-2 rounded-md border p-2.5">
                    <Checkbox
                        checked={data.deduct_materials}
                        onCheckedChange={(checked) => setData('deduct_materials', checked === true)}
                        className="mt-0.5"
                    />
                    <span className="space-y-0.5">
                        <span className="block text-sm font-medium">يتم خصم الخامات من العمولة</span>
                        <span className="text-muted-foreground block text-xs">
                            تُطرح تكلفة المنتج من قاعدة عمولة الموظف قبل تطبيق النسبة. عند إلغائه تُحسب العمولة على البيع كاملاً (صافياً من الضريبة)
                            في الفواتير الجديدة. لا أثر له على العمولة بمبلغ ثابت.
                        </span>
                    </span>
                </label>
                <InputError message={err.deduct_materials} />

                <NoteExamplesField value={data.note_examples} onChange={(next) => setData('note_examples', next)} error={noteError} />

                <DialogFooter>
                    <Button variant="outline" onClick={() => onOpenChange(false)}>
                        إلغاء
                    </Button>
                    <Button onClick={submit} disabled={processing}>
                        حفظ
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
