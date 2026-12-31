import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { postJson, UploadError } from '@/lib/upload';
import { type InertiaFormProps } from '@inertiajs/react';
import { type ReactNode, useState } from 'react';

interface PreviewRow {
    name: string;
    branch?: string;
    before: string;
    after: string;
}

interface Props<T extends { action: string }> {
    /** Answers `preview: true` with {rows}, and applies the change without it. */
    url: string;
    ids: number[];
    form: InertiaFormProps<T>;
    itemHeader: string;
    onOpenChange: (open: boolean) => void;
    onDone: () => void;
    /** The action's fields */
    children: ReactNode;
}

/** Bulk editing of products and services — preview the changes row by row, then approve. */
export default function BulkEditShell<T extends { action: string }>({ url, ids, form, itemHeader, onOpenChange, onDone, children }: Props<T>) {
    // A preview stands only for the values it was computed from: any edit makes a new data object.
    const [preview, setPreview] = useState<{ data: T; rows: PreviewRow[] } | null>(null);
    const rows = preview?.data === form.data ? preview.rows : null;
    const hasBranch = rows?.some((r) => r.branch) ?? false;

    async function loadPreview() {
        try {
            form.clearErrors();
            const { rows } = await postJson<{ rows: PreviewRow[] }>(url, { ...form.data, ids, preview: true });
            setPreview({ data: form.data, rows });
        } catch (e) {
            if (!(e instanceof UploadError)) throw e;
            // 422: the first message for each field; anything else (403…) under the action field.
            const errors = Object.keys(e.errors).length
                ? Object.fromEntries(Object.entries(e.errors).map(([k, v]) => [k, v[0]]))
                : { action: e.message };
            form.setError(errors as Parameters<typeof form.setError>[0]);
        }
    }

    function apply() {
        form.transform((data) => ({ ...data, ids }));
        form.post(url, { preserveScroll: true, onSuccess: onDone });
    }

    return (
        <Dialog open onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>تعديل جماعي — {ids.length} صفّاً</DialogTitle>
                </DialogHeader>

                {children}

                {rows && (
                    <table className="w-full text-sm">
                        <thead className="text-muted-foreground text-xs">
                            <tr>
                                <th className="py-1 text-start">{itemHeader}</th>
                                {hasBranch && <th className="text-start">الفرع</th>}
                                <th className="text-start">قبل</th>
                                <th className="text-start">بعد</th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((r, i) => (
                                <tr key={i} className="border-t">
                                    <td className="py-1">{r.name}</td>
                                    {hasBranch && <td>{r.branch}</td>}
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
                        <Button onClick={loadPreview}>معاينة</Button>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
