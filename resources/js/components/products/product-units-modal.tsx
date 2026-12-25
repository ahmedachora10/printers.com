import productUnits from '@/actions/App/Http/Controllers/ProductUnitController';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { type ProductUnit } from '@/types/product-unit';
import { router, useForm } from '@inertiajs/react';
import { Check, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';

interface Props {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    units: ProductUnit[];
}

/**
 * The general measuring units (piece, linear meter, roll, carton…) — for the super admin alone.
 * Adding, renaming and deleting an unused unit, without a separate page.
 */
export default function ProductUnitsModal({ open, onOpenChange, units }: Props) {
    const add = useForm({ name: '' });
    const [names, setNames] = useState<Record<number, string>>({});
    const [errors, setErrors] = useState<Record<string, string>>({});

    function submitNew(e: React.FormEvent) {
        e.preventDefault();
        add.post(productUnits.store().url, { preserveScroll: true, onSuccess: () => add.reset() });
    }

    function rename(unit: ProductUnit) {
        router.put(
            productUnits.update(unit.id).url,
            { name: names[unit.id] },
            {
                preserveScroll: true,
                onSuccess: () => setNames(({ [unit.id]: _done, ...rest }) => rest),
                onError: setErrors,
            },
        );
    }

    function remove(unit: ProductUnit) {
        router.delete(productUnits.destroy(unit.id).url, { preserveScroll: true, onError: setErrors });
    }

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-w-md">
                <DialogHeader>
                    <DialogTitle>وحدات القياس</DialogTitle>
                </DialogHeader>

                <form onSubmit={submitNew} className="flex items-start gap-2">
                    <div className="flex-1">
                        <Input value={add.data.name} onChange={(e) => add.setData('name', e.target.value)} placeholder="وحدة جديدة، مثل: رول" />
                        <InputError message={add.errors.name} />
                    </div>
                    <Button type="submit" size="sm" disabled={add.processing || !add.data.name.trim()}>
                        <Plus className="size-4" /> إضافة
                    </Button>
                </form>

                <InputError message={errors.unit ?? errors.name} />

                <ul className="max-h-80 divide-y overflow-y-auto rounded-md border">
                    {units.map((unit) => {
                        const draft = names[unit.id];
                        const dirty = draft !== undefined && draft.trim() !== '' && draft !== unit.name;

                        return (
                            <li key={unit.id} className="flex items-center gap-2 p-2">
                                <Input
                                    className="h-8"
                                    value={draft ?? unit.name}
                                    onChange={(e) => setNames((prev) => ({ ...prev, [unit.id]: e.target.value }))}
                                />
                                <Button size="sm" variant="outline" disabled={!dirty} onClick={() => rename(unit)} title="حفظ الاسم">
                                    <Check className="size-4" />
                                </Button>
                                <Button size="sm" variant="outline" onClick={() => remove(unit)} title="حذف">
                                    <Trash2 className="size-4 text-red-600" />
                                </Button>
                            </li>
                        );
                    })}
                </ul>
                <p className="text-muted-foreground text-xs">الوحدة المستعملة في منتج لا تُحذف.</p>
            </DialogContent>
        </Dialog>
    );
}
