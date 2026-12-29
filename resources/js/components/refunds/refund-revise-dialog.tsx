import { ReceiptField } from '@/components/invoices/receipt-field';
import { type PaymentMethodOption } from '@/components/invoices/record-payment-modal';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { formatCurrency, todayIso } from '@/lib/utils';
import refunds from '@/routes/refunds';
import { type InvoiceRefund } from '@/types/invoice';
import { router } from '@inertiajs/react';
import { Check, Undo2 } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';

export type RefundRevision = { refund: InvoiceRefund; mode: 'edit' | 'undo' };

/**
 * Urgent — editing a refund (the amount, refund method and day) or undoing it, for the super admin and
 * the branch manager. The reason is mandatory in both cases: it is written in the activity log with
 * the value before the edit and after it.
 */
export default function RefundReviseDialog({
    revision,
    maxAmount,
    paymentMethods,
    onClose,
}: {
    revision: RefundRevision | null;
    /** The maximum amount for this refund: what was collected minus the other refunds */
    maxAmount: number;
    paymentMethods: PaymentMethodOption[];
    onClose: () => void;
}) {
    const refund = revision?.refund;
    const [amount, setAmount] = useState(String(refund?.amount ?? ''));
    const [methodId, setMethodId] = useState(refund?.paymentMethodId ? String(refund.paymentMethodId) : '');
    // The server sends its own offset, so the first ten characters are the refund's day.
    const originalDate = refund?.createdAt?.slice(0, 10) ?? '';
    const [date, setDate] = useState(originalDate);
    const [receipts, setReceipts] = useState<File[]>([]);
    const [reason, setReason] = useState('');
    const [processing, setProcessing] = useState(false);

    if (!revision || !refund) {
        return null;
    }

    const undo = revision.mode === 'undo';
    const value = Number(amount);
    const amountValid = value > 0 && value <= maxAmount;
    const changed = value !== refund.amount || methodId !== String(refund.paymentMethodId ?? '') || date !== originalDate || receipts.length > 0;
    const needsReceipt = refund.receipts.length === 0 && paymentMethods.find((m) => String(m.id) === methodId)?.requiresAttachment === true;
    const canSubmit =
        !processing &&
        reason.trim() !== '' &&
        (undo || (amountValid && methodId !== '' && date !== '' && changed && (!needsReceipt || receipts.length > 0)));

    const options = {
        preserveScroll: true,
        onSuccess: () => {
            toast.success(undo ? 'تم التراجع عن المرتجع.' : 'تم تعديل المرتجع.');
            onClose();
        },
        onError: (e: Record<string, string>) => toast.error(Object.values(e)[0] ?? 'تعذّر تنفيذ الطلب.'),
        onFinish: () => setProcessing(false),
    };

    function submit() {
        setProcessing(true);

        if (undo) {
            router.delete(refunds.destroy(refund!.id).url, { ...options, data: { reason: reason.trim() } });
        } else {
            // Files go through a multipart POST, so PATCH is spoofed.
            router.post(
                refunds.update(refund!.id).url,
                {
                    _method: 'patch',
                    amount,
                    payment_method_id: methodId,
                    refund_date: date,
                    reason: reason.trim(),
                    receipts,
                },
                options,
            );
        }
    }

    return (
        <Dialog open onOpenChange={(open) => !open && !processing && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{undo ? 'التراجع عن المرتجع' : 'تعديل المرتجع'}</DialogTitle>
                    <DialogDescription>
                        {undo
                            ? `يُلغى مرتجع ${formatCurrency(refund.amount)} وتعود الفاتورة إلى حالتها قبله، وتُعاد العمولة ونقاط الولاء${refund.stockReversed ? ' ويُصرف المخزون المُرجَع من جديد' : ''}.`
                            : 'تُعاد العمولة ونقاط الولاء والتقارير إلى المبلغ الجديد تلقائياً، وتعود الفاتورة إلى حالتها السابقة متى نقص المرتجع عن المحصَّل.'}
                    </DialogDescription>
                </DialogHeader>

                {!undo && (
                    <>
                        <div className="space-y-1">
                            <label htmlFor="revise-amount" className="text-sm font-medium">
                                مبلغ المرتجع (الحدّ الأقصى {formatCurrency(maxAmount)})
                            </label>
                            <Input
                                id="revise-amount"
                                type="number"
                                inputMode="decimal"
                                min="0.01"
                                max={maxAmount}
                                step="0.01"
                                dir="ltr"
                                value={amount}
                                onChange={(e) => setAmount(e.target.value)}
                                disabled={processing}
                                aria-invalid={!amountValid}
                            />
                            {!amountValid && <p className="text-destructive text-xs">أدخل مبلغاً أكبر من صفر ولا يتجاوز ما حُصِّل.</p>}
                        </div>
                        <div className="space-y-1">
                            <label htmlFor="revise-method" className="text-sm font-medium">
                                طريقة ردّ المبلغ
                            </label>
                            <Select value={methodId} onValueChange={setMethodId} disabled={processing}>
                                <SelectTrigger id="revise-method">
                                    <SelectValue placeholder="نقدي، شبكة، تحويل بنكي…" />
                                </SelectTrigger>
                                <SelectContent>
                                    {paymentMethods.map((m) => (
                                        <SelectItem key={m.id} value={String(m.id)}>
                                            {m.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="space-y-1">
                            <label htmlFor="revise-date" className="text-sm font-medium">
                                تاريخ المرتجع
                            </label>
                            <Input
                                id="revise-date"
                                type="date"
                                max={todayIso()}
                                value={date}
                                onChange={(e) => setDate(e.target.value)}
                                disabled={processing}
                            />
                        </div>
                        <ReceiptField id="revise-receipt" optional={!needsReceipt} onChange={setReceipts} disabled={processing} />
                    </>
                )}

                <div className="space-y-1">
                    <label htmlFor="revise-reason" className="text-sm font-medium">
                        {undo ? 'سبب التراجع' : 'سبب التعديل'}
                    </label>
                    <textarea
                        id="revise-reason"
                        rows={3}
                        value={reason}
                        onChange={(e) => setReason(e.target.value)}
                        disabled={processing}
                        className="border-input bg-background placeholder:text-muted-foreground focus-visible:ring-ring flex min-h-[80px] w-full rounded-md border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none disabled:opacity-50"
                    />
                </div>

                <DialogFooter>
                    <Button variant="outline" onClick={onClose} disabled={processing}>
                        إلغاء
                    </Button>
                    <Button variant={undo ? 'destructive' : 'default'} disabled={!canSubmit} onClick={submit}>
                        {undo ? <Undo2 className="size-4" /> : <Check className="size-4" />} {undo ? 'تأكيد التراجع' : 'حفظ التعديل'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
