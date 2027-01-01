import BulkEditShell from '@/components/bulk-edit-shell';
import InputError from '@/components/input-error';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import productMasters from '@/routes/inventory/product-masters';
import { type Option } from '@/types/product';
import { useForm } from '@inertiajs/react';

interface Props {
    ids: number[];
    branches: Option[];
    onOpenChange: (open: boolean) => void;
    onDone: () => void;
}

/** Link the selected cards to one or more branches — preview row by row, then approve. */
export default function MasterBulkLinkDialog({ ids, branches, onOpenChange, onDone }: Props) {
    const form = useForm({ action: 'branches', branch_ids: [] as number[], source_branch_id: '' });
    const { branch_ids: chosen, source_branch_id: source } = form.data;

    return (
        <BulkEditShell url={productMasters.bulkLink().url} ids={ids} form={form} itemHeader="المنتج" onOpenChange={onOpenChange} onDone={onDone}>
            <div className="space-y-4">
                <div className="space-y-2">
                    <Label>ربط بالفروع</Label>
                    <label className="flex items-center gap-2 text-sm font-medium">
                        <Checkbox
                            checked={branches.length > 0 && chosen.length === branches.length}
                            onCheckedChange={(on) => form.setData('branch_ids', on === true ? branches.map((b) => b.id) : [])}
                        />
                        كل الفروع
                    </label>
                    <div className="grid grid-cols-2 gap-2">
                        {branches.map((b) => (
                            <label key={b.id} className="flex items-center gap-2 text-sm">
                                <Checkbox
                                    checked={chosen.includes(b.id)}
                                    onCheckedChange={(on) =>
                                        form.setData('branch_ids', on === true ? [...chosen, b.id] : chosen.filter((id) => id !== b.id))
                                    }
                                />
                                {b.name}
                            </label>
                        ))}
                    </div>
                    <InputError message={form.errors.branch_ids} />
                </div>

                <div className="space-y-1">
                    <Label htmlFor="source_branch">نسخ الأسعار من فرع</Label>
                    <Select value={source} onValueChange={(v) => form.setData('source_branch_id', v)}>
                        <SelectTrigger id="source_branch">
                            <SelectValue placeholder="أول فرع مربوط بكل منتج" />
                        </SelectTrigger>
                        <SelectContent>
                            {branches.map((b) => (
                                <SelectItem key={b.id} value={String(b.id)}>
                                    {b.name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <InputError message={form.errors.source_branch_id} />
                    <p className="text-muted-foreground text-xs">
                        المنتج غير الموجود في هذا الفرع يأخذ أسعار أول فرع مربوط به، وغير المربوط بأي فرع يُربط موقوفاً حتى يُراجَع سعره ويُفعَّل.
                    </p>
                </div>
                {/* ids, or a refusal: BulkEditShell puts them under the action key. */}
                <InputError message={form.errors.action ?? (form.errors as Record<string, string>).ids} />
            </div>
        </BulkEditShell>
    );
}
