import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { type SharedData } from '@/types';
import { router, usePage } from '@inertiajs/react';
import { Paperclip, X } from 'lucide-react';

/**
 * The transfer receipts attachment field — the single form shown by every screen that chooses a
 * payment method requiring an attachment: the service POS, the product POS, the record payment
 * dialog, the edit invoice payment method dialog, and refunds.
 *
 * The types and limits here mirror the server's rules (HasReceiptMedia::receiptRules: up to 5
 * files, `mimes:jpg,jpeg,png,webp,pdf` and `max:5120`) — changing one requires changing the other.
 */

export const RECEIPT_ACCEPT = 'image/jpeg,image/png,image/webp,application/pdf';

/** A saved receipt with its protected link. */
export interface ReceiptFile {
    id: number;
    name: string;
    url: string;
}

/** The field's error whatever its key: `receipts` for the list or `receipts.N` for a specific file. */
export function receiptError(errors: Record<string, string | undefined>): string | undefined {
    return errors.receipts ?? Object.entries(errors).find(([key]) => key.startsWith('receipts.'))?.[1];
}

interface ReceiptFieldProps {
    /** The field's id — must be unique within a page. */
    id: string;
    onChange: (files: File[]) => void;
    error?: string;
    disabled?: boolean;
    /** The chosen method does not require a receipt, but one may still be attached. */
    optional?: boolean;
    /** Previously saved receipts, if any: uploading adds to them and does not replace them. */
    existing?: ReceiptFile[];
}

export function ReceiptField({ id, onChange, error, disabled, optional = false, existing = [] }: ReceiptFieldProps) {
    return (
        <div className="space-y-1.5 rounded-md border border-amber-500/40 bg-amber-500/10 p-3">
            <Label htmlFor={id} className="flex items-center gap-1.5 text-sm text-amber-700 dark:text-amber-400">
                <Paperclip className="size-4" /> إيصال التحويل{' '}
                {existing.length > 0 ? (
                    <span className="text-muted-foreground font-normal">(اختياري — يُضاف إلى المرفق الحالي)</span>
                ) : optional ? (
                    <span className="text-muted-foreground font-normal">(اختياري)</span>
                ) : (
                    '(مطلوب)'
                )}
            </Label>
            <ReceiptLinks receipts={existing} />
            <Input
                id={id}
                type="file"
                multiple
                accept={RECEIPT_ACCEPT}
                disabled={disabled}
                onChange={(e) => onChange(Array.from(e.target.files ?? []))}
                className="cursor-pointer"
            />
            <p className="text-muted-foreground text-xs">حتى 5 ملفات — صورة (jpg, png, webp) أو PDF، كلٌّ بحد أقصى 5 ميجابايت.</p>
            {error && <p className="text-destructive text-xs">{error}</p>}
        </div>
    );
}

/**
 * Links to the saved receipts. A bare tag, not Link: the destination is a file streamed from the
 * private disk, not an Inertia page. Deleting is for the branch manager and super admin alone (and
 * the server checks).
 */
export function ReceiptLinks({ receipts }: { receipts: ReceiptFile[] }) {
    const role = usePage<SharedData>().props.auth.role;
    const canDelete = role === 'super-admin' || role === 'branch-admin';

    if (receipts.length === 0) return null;

    return (
        <span className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs">
            {receipts.map((receipt, i) => (
                <span key={receipt.id} className="inline-flex items-center gap-1">
                    <a
                        href={receipt.url}
                        target="_blank"
                        rel="noopener noreferrer"
                        title={receipt.name}
                        className="text-primary inline-flex items-center gap-1 hover:underline"
                    >
                        <Paperclip className="size-3" /> {receipts.length > 1 ? `الإيصال ${i + 1}` : 'الإيصال'}
                    </a>
                    {canDelete && (
                        <button
                            type="button"
                            title="حذف الإيصال"
                            className="text-muted-foreground hover:text-destructive"
                            onClick={() =>
                                window.confirm('حذف هذا الإيصال نهائياً؟') &&
                                router.delete(`/invoices/receipts/${receipt.id}`, { preserveScroll: true })
                            }
                        >
                            <X className="size-3" />
                            <span className="sr-only">حذف الإيصال</span>
                        </button>
                    )}
                </span>
            ))}
        </span>
    );
}
