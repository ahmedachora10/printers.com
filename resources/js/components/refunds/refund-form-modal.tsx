import { ReceiptField, receiptError } from '@/components/invoices/receipt-field';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { formatCurrency, todayIso } from '@/lib/utils';
import { store } from '@/routes/refunds';
import { type SharedData } from '@/types';
import { type InvoiceLookupResult } from '@/types/refund';
import { useForm, usePage } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import InputError from '../input-error';

interface Props {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** Pre-fill and auto-look-up a specific invoice (e.g. from the invoice details page). */
    presetNumber?: string;
}

export default function RefundFormModal({ open, onOpenChange, presetNumber }: Props) {
    const [number, setNumber] = useState(presetNumber ?? '');
    const [looking, setLooking] = useState(false);
    const [invoice, setInvoice] = useState<InvoiceLookupResult | null>(null);

    // Task 300: only the two managers choose the refund's day.
    const { role } = usePage<SharedData>().props.auth;
    const canPickDate = role === 'super-admin' || role === 'branch-admin';

    const { data, setData, post, processing, errors, reset } = useForm({
        source_type: '' as string,
        invoice_id: 0,
        amount: '' as number | string,
        reason: '',
        reverse_stock: false as boolean,
        payment_method_id: '' as string,
        refund_date: todayIso(),
        receipts: [] as File[],
    });

    // When opened for a specific invoice, resolve it immediately.
    useEffect(() => {
        if (open && presetNumber && !invoice) {
            handleLookup(presetNumber);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, presetNumber]);

    async function handleLookup(value?: string) {
        const q = (value ?? number).trim();
        if (!q) return;
        setLooking(true);
        try {
            const res = await fetch(`/refunds/lookup?number=${encodeURIComponent(q)}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const result = await res.json();
            if (result.found) {
                const inv: InvoiceLookupResult = result.invoice;
                if (inv.refundable <= 0) {
                    toast.error('تم إرجاع كامل مبلغ هذه الفاتورة.');
                    setInvoice(null);
                    return;
                }
                setInvoice(inv);
                setData('source_type', inv.type);
                setData('invoice_id', inv.id);
                setData('amount', inv.refundable);
                setData('reverse_stock', (inv.hasProducts || inv.hasMaterials) && !inv.stockReversed);
            } else {
                setInvoice(null);
                toast.error(result.message ?? 'لم يتم العثور على الفاتورة.');
            }
        } catch {
            toast.error('تعذر البحث عن الفاتورة.');
        } finally {
            setLooking(false);
        }
    }

    function handleSubmit(e: React.FormEvent) {
        e.preventDefault();
        if (!invoice) return;

        post(store.url(), {
            preserveScroll: true,
            onSuccess: () => {
                onOpenChange(false);
                reset();
                setInvoice(null);
                setNumber('');
            },
        });
    }

    // Task 213: a refund method that requires an attachment (a transfer) ⇒ the transfer receipt is
    // mandatory.
    const methodNeedsReceipt = invoice?.paymentMethods.find((m) => String(m.id) === data.payment_method_id)?.requiresAttachment === true;

    // A product invoice returns its goods, and a service invoice returns its materials — both once
    // only.
    const canReverseStock = !!invoice && (invoice.hasProducts || invoice.hasMaterials) && !invoice.stockReversed;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>إنشاء مرتجع</DialogTitle>
                </DialogHeader>

                <div className="space-y-4 py-2">
                    <div className="space-y-1">
                        <Label htmlFor="invoice-number">رقم الفاتورة</Label>
                        <div className="flex gap-2">
                            <Input
                                id="invoice-number"
                                value={number}
                                onChange={(e) => setNumber(e.target.value)}
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter') {
                                        e.preventDefault();
                                        handleLookup();
                                    }
                                }}
                                placeholder="INV-001-00001"
                                dir="ltr"
                                readOnly={!!presetNumber}
                            />
                            {!presetNumber && (
                                <Button type="button" variant="outline" onClick={() => handleLookup()} disabled={looking}>
                                    <Search className="size-4" />
                                </Button>
                            )}
                        </div>
                        <InputError message={errors.invoice_id} />
                    </div>

                    {invoice && (
                        <form id="refund-form" onSubmit={handleSubmit} className="space-y-4">
                            <div className="bg-muted/40 space-y-1.5 rounded-lg border p-3 text-sm">
                                <div className="flex items-center justify-between">
                                    <span className="text-muted-foreground">النوع</span>
                                    <span className="font-medium">{invoice.typeLabel}</span>
                                </div>
                                <div className="flex items-center justify-between">
                                    <span className="text-muted-foreground">العميل</span>
                                    <span>{invoice.customerName ?? 'عميل نقدي'}</span>
                                </div>
                                <div className="flex items-center justify-between">
                                    <span className="text-muted-foreground">إجمالي الفاتورة</span>
                                    <span className="font-medium" dir="ltr">
                                        {formatCurrency(invoice.totalAmount)}
                                    </span>
                                </div>
                                {/* An invoice settled at the sale has its total as its collected
                                    amount, so the line is not repeated unless the two differ — that
                                    is, if it has a deposit and payments. */}
                                {invoice.collectedAmount !== invoice.totalAmount && (
                                    <div className="flex items-center justify-between">
                                        <span className="text-muted-foreground">المحصَّل من العميل</span>
                                        <span className="font-medium" dir="ltr">
                                            {formatCurrency(invoice.collectedAmount)}
                                        </span>
                                    </div>
                                )}
                                {invoice.alreadyRefunded > 0 && (
                                    <div className="flex items-center justify-between">
                                        <span className="text-muted-foreground">سبق إرجاعه</span>
                                        <span className="font-medium" dir="ltr">
                                            {formatCurrency(invoice.alreadyRefunded)}
                                        </span>
                                    </div>
                                )}
                                <div className="flex items-center justify-between">
                                    <span className="text-muted-foreground">المبلغ القابل للإرجاع</span>
                                    <span className="font-semibold text-amber-600" dir="ltr">
                                        {formatCurrency(invoice.refundable)}
                                    </span>
                                </div>
                            </div>

                            <div className="space-y-1">
                                <Label htmlFor="amount">مبلغ المرتجع</Label>
                                <Input
                                    id="amount"
                                    type="number"
                                    step="0.01"
                                    min="0.01"
                                    max={invoice.refundable}
                                    value={data.amount}
                                    onChange={(e) => setData('amount', e.target.value)}
                                    dir="ltr"
                                />
                                <InputError message={errors.amount} />
                            </div>

                            {/* Task 131: the refund is subtracted from it in the sales report on the day it is carried out. */}
                            <div className="space-y-1">
                                <Label htmlFor="refund-method">طريقة ردّ المبلغ</Label>
                                <Select value={data.payment_method_id} onValueChange={(v) => setData('payment_method_id', v)}>
                                    <SelectTrigger id="refund-method">
                                        <SelectValue placeholder="نقداً أو تحويل بنكي…" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {invoice.paymentMethods.map((m) => (
                                            <SelectItem key={m.id} value={String(m.id)}>
                                                {m.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <InputError message={errors.payment_method_id} />
                            </div>

                            {methodNeedsReceipt && (
                                <ReceiptField
                                    id="refund-receipt"
                                    onChange={(files) => setData('receipts', files)}
                                    error={receiptError(errors)}
                                    disabled={processing}
                                />
                            )}

                            {canPickDate && (
                                <div className="space-y-1">
                                    <Label htmlFor="refund-date">تاريخ المرتجع</Label>
                                    <Input
                                        id="refund-date"
                                        type="date"
                                        required
                                        max={todayIso()}
                                        value={data.refund_date}
                                        onChange={(e) => setData('refund_date', e.target.value)}
                                    />
                                    <p className="text-muted-foreground text-xs">يُخصم المبلغ والعمولة في هذا اليوم.</p>
                                    <InputError message={errors.refund_date} />
                                </div>
                            )}

                            <div className="space-y-1">
                                <Label htmlFor="reason">سبب الإرجاع</Label>
                                <textarea
                                    id="reason"
                                    rows={3}
                                    value={data.reason}
                                    onChange={(e: React.ChangeEvent<HTMLTextAreaElement>) => setData('reason', e.target.value)}
                                    placeholder="سبب إرجاع الفاتورة..."
                                    className="border-input bg-background ring-offset-background placeholder:text-muted-foreground focus-visible:ring-ring flex min-h-[80px] w-full rounded-md border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50"
                                />
                                <InputError message={errors.reason} />
                            </div>

                            {canReverseStock && (
                                <label className="flex items-center gap-2 rounded-md border p-3 text-sm">
                                    <Checkbox
                                        checked={data.reverse_stock}
                                        onCheckedChange={(checked) => setData('reverse_stock', checked === true)}
                                    />
                                    <span>{invoice.type === 'service' ? 'إرجاع خامات الفاتورة إلى المخزون' : 'إرجاع المنتجات إلى المخزون'}</span>
                                </label>
                            )}

                            {(invoice.hasProducts || invoice.hasMaterials) && invoice.stockReversed && (
                                <p className="text-muted-foreground text-xs">تم إرجاع مخزون هذه الفاتورة مسبقاً.</p>
                            )}
                        </form>
                    )}
                </div>

                <DialogFooter>
                    <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={processing}>
                        إلغاء
                    </Button>
                    <Button type="submit" form="refund-form" disabled={processing || !invoice}>
                        {processing ? 'جاري الحفظ...' : 'تأكيد المرتجع'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
