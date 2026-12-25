import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import productMasters from '@/routes/inventory/product-masters';
import { type ProductMaster } from '@/types/product';
import { useForm } from '@inertiajs/react';
import { useState } from 'react';

interface Props {
    master: ProductMaster;
    onClose: () => void;
}

const split = (text: string) =>
    text
        .split(/[,،\n]/)
        .map((s) => s.trim())
        .filter(Boolean);

/**
 * The card's variants: colors × sizes — each variant has its own SKU (generated from the parent's
 * if left out) and its balance in each branch, and is linked to the parent's own branches.
 */
export default function MasterVariantsModal({ master, onClose }: Props) {
    const [colors, setColors] = useState('');
    const [sizes, setSizes] = useState('');
    const form = useForm<{ variants: { color: string; size: string; sku: string }[] }>({ variants: [] });

    function generate() {
        const c = split(colors);
        const s = split(sizes);
        const rows = (c.length ? c : ['']).flatMap((color) => (s.length ? s : ['']).map((size) => ({ color, size, sku: '' })));
        form.setData(
            'variants',
            rows.filter((r) => r.color || r.size),
        );
    }

    function submit(e: React.FormEvent) {
        e.preventDefault();
        form.post(productMasters.variants.store(master.id).url, { preserveScroll: true, onSuccess: onClose });
    }

    const errors = form.errors as Record<string, string>;

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>متغيّرات «{master.name}»</DialogTitle>
                </DialogHeader>

                <div className="grid grid-cols-2 gap-3">
                    <div className="space-y-1">
                        <Label>الألوان</Label>
                        <Input value={colors} onChange={(e) => setColors(e.target.value)} placeholder="أحمر، أزرق، أسود" />
                    </div>
                    <div className="space-y-1">
                        <Label>المقاسات</Label>
                        <Input value={sizes} onChange={(e) => setSizes(e.target.value)} placeholder="S، M، L" />
                    </div>
                </div>
                <Button type="button" variant="outline" size="sm" onClick={generate} disabled={!colors.trim() && !sizes.trim()}>
                    توليد المتغيّرات
                </Button>

                {master.variants && master.variants.length > 0 && (
                    <p className="text-muted-foreground text-xs">
                        الموجود: {master.variants.map((v) => [v.color, v.size].filter(Boolean).join(' / ')).join('، ')}
                    </p>
                )}

                <form id="variants-form" onSubmit={submit} className="max-h-80 space-y-2 overflow-y-auto">
                    {form.data.variants.map((row, i) => (
                        <div key={i} className="grid grid-cols-3 items-start gap-2">
                            <span className="pt-2 text-sm">{[row.color, row.size].filter(Boolean).join(' / ')}</span>
                            <div className="col-span-2">
                                <Input
                                    dir="ltr"
                                    className="font-mono"
                                    placeholder={`${master.sku}-…`}
                                    value={row.sku}
                                    onChange={(e) =>
                                        form.setData(
                                            'variants',
                                            form.data.variants.map((v, j) => (j === i ? { ...v, sku: e.target.value.toUpperCase() } : v)),
                                        )
                                    }
                                />
                                <InputError message={errors[`variants.${i}.color`] ?? errors[`variants.${i}.sku`]} />
                            </div>
                        </div>
                    ))}
                    <InputError message={errors.variants} />
                </form>

                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        إلغاء
                    </Button>
                    <Button type="submit" form="variants-form" disabled={form.processing || form.data.variants.length === 0}>
                        إضافة {form.data.variants.length || ''} متغيّر
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
