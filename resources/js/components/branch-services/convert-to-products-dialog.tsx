import { convertToProducts } from '@/actions/App/Http/Controllers/BranchServiceController';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { isMeasured, unitSuffix } from '@/lib/service-pricing';
import { formatCurrency } from '@/lib/utils';
import { type BranchProductOption, type BranchService } from '@/types/branch-service';
import { useForm } from '@inertiajs/react';

interface Option {
    id: number;
    name: string;
}

type Row = {
    branch_service_id: number;
    /** '' = a new product */
    product_id: string;
    sku: string;
    selling_price: string;
    cost_price: string;
    opening_stock: string;
};

interface Props {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    services: BranchService[];
    products: BranchProductOption[];
    categories: Option[];
    units: Option[];
}

const NEW = 'new';

/**
 * Client answers (5 December 2026): a service entered as a service becomes a stock product — the
 * same row, so its commissions and invoices remain. A row per service: an existing product or a new
 * one, with the service's price and the product's price both visible so either, or another, can be
 * adopted.
 */
export default function ConvertToProductsDialog({ open, onOpenChange, services, products, categories, units }: Props) {
    const { data, setData, post, processing, errors, transform, reset } = useForm<{
        category_id: string;
        unit_id: string;
        rows: Row[];
    }>({
        category_id: '',
        unit_id: '',
        rows: services.map((s) => ({
            branch_service_id: s.id,
            product_id: '',
            sku: '',
            selling_price: String(s.pricePerSqm),
            cost_price: String(s.materialsCost),
            opening_stock: '',
        })),
    });

    const err = errors as Record<string, string | undefined>;
    const rowErrors = (i: number) =>
        Object.entries(err)
            .filter(([key]) => key.startsWith(`rows.${i}.`))
            .map(([, message]) => message);

    const setRow = (i: number, patch: Partial<Row>) =>
        setData(
            'rows',
            data.rows.map((r, j) => (j === i ? { ...r, ...patch } : r)),
        );

    // The existing product: from the branch, not linked, and with the same pricing type — and not
    // chosen for two services.
    const candidates = (service: BranchService, i: number) =>
        products.filter(
            (p) => !p.linked && p.pricingType === service.pricingType && !data.rows.some((r, j) => j !== i && r.product_id === String(p.id)),
        );

    const needsShared = data.rows.some((r) => r.product_id === '');

    function submit() {
        transform((d) => ({
            rows: d.rows.map((r) =>
                r.product_id
                    ? { ...r, sku: null }
                    : { ...r, product_id: null, category_id: d.category_id || null, unit_id: d.unit_id || null, sku: r.sku || null },
            ),
        }));
        post(convertToProducts.url(), {
            preserveScroll: true,
            onSuccess: () => {
                reset();
                onOpenChange(false);
            },
        });
    }

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="flex max-h-[90vh] flex-col sm:max-w-5xl">
                <DialogHeader>
                    <DialogTitle>تحويل إلى منتجات</DialogTitle>
                    <DialogDescription>
                        تصير الخدمة منتج مخزون يُخصم عند أول دفعة، وتبقى عمولاتها وحدود سعرها وفواتيرها السابقة كما هي. السعر المعتمد يسري على المنتج
                        وعلى البيع من نقطة البيع.
                    </DialogDescription>
                </DialogHeader>

                <div className="min-h-0 flex-1 space-y-4 overflow-y-auto">
                    {needsShared && (
                        <div className="grid gap-3 rounded-md border p-3 sm:grid-cols-2">
                            <div className="space-y-1">
                                <Label>فئة المنتجات الجديدة</Label>
                                <Select value={data.category_id} onValueChange={(v) => setData('category_id', v)}>
                                    <SelectTrigger>
                                        <SelectValue placeholder="اختر الفئة" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {categories.map((c) => (
                                            <SelectItem key={c.id} value={String(c.id)}>
                                                {c.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="space-y-1">
                                <Label>وحدة المنتجات الجديدة</Label>
                                <Select value={data.unit_id} onValueChange={(v) => setData('unit_id', v)}>
                                    <SelectTrigger>
                                        <SelectValue placeholder="اختر الوحدة" />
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
                        </div>
                    )}

                    <InputError message={err.rows} />

                    <table className="w-full text-sm">
                        <thead className="text-muted-foreground text-xs">
                            <tr className="border-b">
                                <th className="p-2 text-start font-medium">الخدمة</th>
                                <th className="p-2 text-start font-medium">المنتج</th>
                                <th className="p-2 text-start font-medium">السعر المعتمد</th>
                                <th className="p-2 text-start font-medium">التكلفة</th>
                                <th className="p-2 text-start font-medium">الرصيد الافتتاحي</th>
                            </tr>
                        </thead>
                        <tbody>
                            {services.map((service, i) => {
                                const row = data.rows[i];
                                const product = products.find((p) => String(p.id) === row.product_id);
                                const suffix = isMeasured(service.pricingType) ? ` /${unitSuffix(service.pricingType)}` : '';
                                const messages = rowErrors(i);

                                return (
                                    <tr key={service.id} className="border-b align-top">
                                        <td className="p-2">
                                            <div className="font-medium">{service.serviceTemplateName}</div>
                                            <div className="text-muted-foreground text-xs">
                                                سعر الخدمة: {formatCurrency(service.pricePerSqm)}
                                                {suffix}
                                            </div>
                                            {messages.map((m) => (
                                                <InputError key={m} message={m} />
                                            ))}
                                        </td>
                                        <td className="w-56 space-y-1 p-2">
                                            <Select
                                                value={row.product_id || NEW}
                                                onValueChange={(v) => {
                                                    const picked = products.find((p) => String(p.id) === v);
                                                    setRow(i, {
                                                        product_id: v === NEW ? '' : v,
                                                        cost_price: String(picked ? picked.costPrice : service.materialsCost),
                                                    });
                                                }}
                                            >
                                                <SelectTrigger>
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value={NEW}>منتج جديد</SelectItem>
                                                    {candidates(service, i).map((p) => (
                                                        <SelectItem key={p.id} value={String(p.id)}>
                                                            {p.name} — {p.sku}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                            {product ? (
                                                <button
                                                    type="button"
                                                    className="text-primary text-xs underline-offset-2 hover:underline"
                                                    onClick={() => setRow(i, { selling_price: String(product.sellingPrice) })}
                                                >
                                                    سعر المنتج: {formatCurrency(product.sellingPrice)}
                                                    {suffix} — اعتمده
                                                </button>
                                            ) : (
                                                <Input
                                                    placeholder="SKU (اختياري)"
                                                    value={row.sku}
                                                    onChange={(e) => setRow(i, { sku: e.target.value })}
                                                />
                                            )}
                                        </td>
                                        <td className="w-32 p-2">
                                            <Input
                                                type="number"
                                                min={0}
                                                step="0.01"
                                                value={row.selling_price}
                                                onChange={(e) => setRow(i, { selling_price: e.target.value })}
                                            />
                                        </td>
                                        <td className="w-32 p-2">
                                            <Input
                                                type="number"
                                                min={0}
                                                step="0.01"
                                                value={row.cost_price}
                                                onChange={(e) => setRow(i, { cost_price: e.target.value })}
                                            />
                                        </td>
                                        <td className="w-32 p-2">
                                            <Input
                                                type="number"
                                                min={0}
                                                step="0.01"
                                                placeholder="0"
                                                value={row.opening_stock}
                                                onChange={(e) => setRow(i, { opening_stock: e.target.value })}
                                            />
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>

                <DialogFooter>
                    <Button variant="outline" onClick={() => onOpenChange(false)}>
                        إلغاء
                    </Button>
                    <Button onClick={submit} disabled={processing}>
                        تحويل {services.length} {services.length === 1 ? 'خدمة' : 'خدمات'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
