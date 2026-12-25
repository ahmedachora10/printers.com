import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { formatCurrency } from '@/lib/utils';
import purchaseRequests from '@/routes/purchase-requests';
import {
    PR_STATUS_BADGE,
    type PrProductOption,
    type PrSupplierOption,
    type PurchaseRequest,
    type PurchaseRequestLine,
} from '@/types/purchase-request';
import { useForm } from '@inertiajs/react';
import { Check, PackagePlus, ShoppingCart, X } from 'lucide-react';
import { useEffect, useState } from 'react';

interface Props {
    request: PurchaseRequest | null;
    onOpenChange: (open: boolean) => void;
    suppliers: PrSupplierOption[];
    /** Task 68: the approver links each line to an inventory product. */
    products: PrProductOption[];
}

/** What the approver settles per line before the stock is fed. */
interface SettledLine {
    // Indexed so the shape stays assignable to useForm's FormDataType.
    [key: string]: string | number;
    id: number;
    product_id: string;
    qty: string;
    unit_cost: string;
}

type Panel = 'none' | 'reject' | 'convert';

/** Task 67: pieces stay whole, square metres keep their two decimals. */
const unitLabel = (isSqm: boolean) => (isSqm ? 'م²' : 'قطعة');
const formatQty = (qty: number) => (Number.isInteger(qty) ? qty.toString() : qty.toFixed(2));

/**
 * Task 89: a muted line showing what was originally requested when what was approved differs. The
 * request is one fact and the decision another, so they stay together instead of one erasing the
 * other.
 */
function RequestedHint({ children }: { children: React.ReactNode }) {
    return <p className="text-muted-foreground mt-0.5 text-[11px]">المطلوب: {children}</p>;
}

export default function PrDetailModal({ request, onOpenChange, suppliers, products }: Props) {
    const [panel, setPanel] = useState<Panel>('none');

    const approveForm = useForm<{ lines: SettledLine[] }>({ lines: [] });

    const rejectForm = useForm({ decision_reason: '' });
    const convertForm = useForm({ supplier_id: '', order_date: new Date().toISOString().slice(0, 10), expected_delivery: '' });

    // Task 68: approving writes one purchase_in movement per line, so the approver first settles
    // what each line is, how much of it is approved and what it costs. A line the requester left
    // free-text starts empty and has to be linked by hand.
    const { setData: setApproveData } = approveForm;
    useEffect(() => {
        setApproveData(
            'lines',
            (request?.lines ?? []).map((line) => ({
                id: line.id,
                product_id: line.productId?.toString() ?? '',
                qty: line.qty.toString(),
                unit_cost: (line.estimatedUnitCost ?? '').toString(),
            })),
        );
    }, [request, setApproveData]);

    const close = () => {
        setPanel('none');
        rejectForm.reset();
        convertForm.reset();
        onOpenChange(false);
    };

    if (!request) return null;

    const branchSuppliers = suppliers.filter((s) => s.branchId === request.branchId);
    // The decision dialog is a read-only record everywhere except here: while
    // the request is still pending and this user is the one who decides.
    const editable = request.canDecide && panel === 'none';
    const processing = approveForm.processing || rejectForm.processing || convertForm.processing;

    // `status` is not one of the form's fields — it is the guard the action
    // raises when a decision has already been taken — so the map is widened.
    const approveErrors = approveForm.errors as Record<string, string | undefined>;

    const settled = approveForm.data.lines;
    const setSettled = (id: number, key: 'product_id' | 'qty' | 'unit_cost', value: string) =>
        approveForm.setData(
            'lines',
            settled.map((line) => (line.id === id ? { ...line, [key]: value } : line)),
        );

    // While the approver is still settling the lines the totals come from what
    // they are typing, not from what the server sent with the request — the
    // quantity and the cost are both theirs to change until they approve.
    const lineSubtotal = (line: PurchaseRequestLine) => {
        if (!editable) return line.estimatedSubtotal;

        const draft = settled.find((l) => l.id === line.id);

        return (Number(draft?.qty) || 0) * (Number(draft?.unit_cost) || 0);
    };

    const total = editable ? (request.lines ?? []).reduce((sum, line) => sum + lineSubtotal(line), 0) : (request.estimatedTotal ?? 0);

    // Every line needs a product, a positive quantity and a cost: a movement
    // cannot be written against a name, its quantity is what enters the stock,
    // and the ledger records the cost that comes with it.
    const readyToApprove =
        settled.length > 0 &&
        settled.length === (request.lines?.length ?? 0) &&
        settled.every((l) => l.product_id !== '' && l.unit_cost !== '' && Number(l.qty) > 0);

    const branchProducts = products.filter((p) => p.branchId === request.branchId);

    // Task 89: was a decision made on any line? Decides whether to show the muted "requested"
    // column.
    const settledAny = (request.lines ?? []).some((line) => line.wasSettled);
    const movements = request.stockMovements ?? [];

    const approve = () => approveForm.patch(purchaseRequests.approve(request.id).url, { onSuccess: close, preserveScroll: true });

    const reject = (e: React.FormEvent) => {
        e.preventDefault();
        rejectForm.patch(purchaseRequests.reject(request.id).url, { onSuccess: close, preserveScroll: true });
    };

    const convert = (e: React.FormEvent) => {
        e.preventDefault();
        convertForm.post(purchaseRequests.convert(request.id).url, { onSuccess: close });
    };

    return (
        <Dialog open onOpenChange={(open) => (open ? undefined : close())}>
            <DialogContent className="sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2">
                        <span>طلب شراء رقم {request.id}</span>
                        <Badge variant="outline" className={PR_STATUS_BADGE[request.status]}>
                            {request.statusLabel}
                        </Badge>
                    </DialogTitle>
                </DialogHeader>

                <div className="max-h-[65vh] space-y-4 overflow-y-auto px-1">
                    <dl className="grid grid-cols-2 gap-3 text-sm sm:grid-cols-3">
                        <div>
                            <dt className="text-muted-foreground">مقدّم الطلب</dt>
                            <dd className="font-medium">{request.requestedByName ?? '—'}</dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">الفرع</dt>
                            <dd className="font-medium">{request.branchName ?? '—'}</dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">تاريخ الطلب</dt>
                            <dd dir="rtl" className="font-medium">
                                {request.createdAt ?? '—'}
                            </dd>
                        </div>
                        {request.decidedByName && (
                            <div>
                                <dt className="text-muted-foreground">القرار من</dt>
                                <dd className="font-medium">{request.decidedByName}</dd>
                            </div>
                        )}
                        {request.decidedAt && (
                            <div>
                                <dt className="text-muted-foreground">تاريخ القرار</dt>
                                <dd dir="rtl" className="font-medium">
                                    {request.decidedAt}
                                </dd>
                            </div>
                        )}
                        {request.purchaseOrderNumber && (
                            <div>
                                <dt className="text-muted-foreground">أمر الشراء</dt>
                                <dd className="font-mono text-xs tracking-wider">{request.purchaseOrderNumber}</dd>
                            </div>
                        )}
                        {request.purchaseOrderSupplierName && (
                            <div>
                                <dt className="text-muted-foreground">المورّد</dt>
                                <dd className="font-medium">{request.purchaseOrderSupplierName}</dd>
                            </div>
                        )}
                    </dl>

                    {request.notes && (
                        <div className="bg-muted/40 rounded-md border p-3 text-sm">
                            <p className="mb-1 font-medium">ملاحظات مقدّم الطلب</p>
                            <p className="text-muted-foreground">{request.notes}</p>
                        </div>
                    )}

                    {request.decisionReason && (
                        <div className="flex gap-2 rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-200">
                            <X className="mt-0.5 size-4 shrink-0" />
                            <div>
                                <p className="font-medium">سبب الرفض</p>
                                <p>{request.decisionReason}</p>
                            </div>
                        </div>
                    )}

                    {editable && (
                        <div className="flex gap-2 rounded-md border border-sky-200 bg-sky-50 p-3 text-sm text-sky-900 dark:border-sky-900 dark:bg-sky-950/40 dark:text-sky-100">
                            <PackagePlus className="mt-0.5 size-4 shrink-0" />
                            <div>
                                <p className="font-medium">الاعتماد يغذّي المخزون مباشرة</p>
                                <p className="text-xs">
                                    اربط كل صنف بمنتج في المخزون واضبط الكمية المعتمدة وتكلفة وحدتها، فتُسجَّل بها حركة إدخال لا تُعدَّل ولا تُحذف بعد
                                    كتابتها. ولن يُحوَّل الطلب بعدها إلى أمر شراء حتى لا تُحتسب الكمية مرّتين.
                                </p>
                            </div>
                        </div>
                    )}

                    {request.stockFedAt && (
                        <div className="flex gap-2 rounded-md border border-green-200 bg-green-50 p-3 text-sm text-green-900 dark:border-green-900 dark:bg-green-950/40 dark:text-green-100">
                            <PackagePlus className="mt-0.5 size-4 shrink-0" />
                            <div>
                                <p className="font-medium">غُذّي المخزون بأصناف هذا الطلب</p>
                                <p className="text-xs">
                                    دخلت الكميات إلى المخزون يوم {request.stockFedAt} عند الاعتماد، فلا يُحوَّل الطلب إلى أمر شراء — أوامر الشراء تبقى
                                    لما يُشترى من مورّد بفاتورة.
                                </p>
                            </div>
                        </div>
                    )}

                    {settledAny && (
                        <p className="text-muted-foreground text-xs">
                            الأرقام أدناه هي <span className="text-foreground font-medium">المعتمدة</span>، وتحتها ما طلبه الموظف حين اختلفا.
                        </p>
                    )}

                    <div className="overflow-x-auto rounded-md border">
                        <table className="w-full text-sm">
                            <thead className="bg-muted/50 text-muted-foreground text-xs">
                                <tr>
                                    <th className="p-2 text-right font-medium">الصنف</th>
                                    <th className="p-2 text-right font-medium">الكمية</th>
                                    <th className="p-2 text-right font-medium">{settledAny ? 'تكلفة الوحدة' : 'السعر التقديري'}</th>
                                    <th className="p-2 text-right font-medium">الإجمالي</th>
                                </tr>
                            </thead>
                            <tbody>
                                {(request.lines ?? []).map((line) => (
                                    <tr key={line.id} className="border-t">
                                        <td className="p-2">
                                            <span>{line.itemName}</span>
                                            {line.productId === null && (
                                                <Badge variant="outline" className="ms-2 border-amber-200 bg-amber-50 text-[10px] text-amber-800">
                                                    غير مُعرَّف بالمخزون
                                                </Badge>
                                            )}
                                            {(line.approvedSku ?? line.sku) && (
                                                <p className="text-muted-foreground mt-0.5 font-mono text-[11px] tracking-wider" dir="ltr">
                                                    {line.approvedSku ?? line.sku}
                                                </p>
                                            )}
                                            {/* The item name the employee wrote — shown when it was approved under another product's name. */}
                                            {line.approvedProductName && line.approvedProductName !== line.requestedItemName && (
                                                <RequestedHint>{line.requestedItemName}</RequestedHint>
                                            )}
                                            {line.notes && <p className="text-muted-foreground mt-0.5 text-xs">{line.notes}</p>}
                                            {editable && (
                                                <div className="mt-1.5 max-w-64">
                                                    <Select
                                                        value={settled.find((l) => l.id === line.id)?.product_id ?? ''}
                                                        onValueChange={(val) => setSettled(line.id, 'product_id', val)}
                                                    >
                                                        <SelectTrigger className="h-8 text-xs">
                                                            <SelectValue placeholder="اربط بمنتج في المخزون" />
                                                        </SelectTrigger>
                                                        <SelectContent>
                                                            {branchProducts.map((product) => (
                                                                <SelectItem key={product.id} value={product.id.toString()}>
                                                                    {product.name}
                                                                </SelectItem>
                                                            ))}
                                                        </SelectContent>
                                                    </Select>
                                                </div>
                                            )}
                                        </td>
                                        <td dir="ltr" className="p-2 text-right tabular-nums">
                                            {/* Task 67: the approver has to see what they are
                                                approving — 2 pieces and 7.10 m² are not the same
                                                request. And what was asked for is not always what is
                                                bought, so it is theirs to fix. */}
                                            {editable ? (
                                                <div className="flex items-center justify-end gap-1">
                                                    <Input
                                                        type="number"
                                                        min="0.01"
                                                        step="0.01"
                                                        dir="ltr"
                                                        className="h-8 w-24 text-right"
                                                        placeholder="الكمية"
                                                        value={settled.find((l) => l.id === line.id)?.qty ?? ''}
                                                        onChange={(e) => setSettled(line.id, 'qty', e.target.value)}
                                                    />
                                                    <span className="text-muted-foreground text-xs">{unitLabel(line.isSqm)}</span>
                                                </div>
                                            ) : (
                                                <>
                                                    {formatQty(line.qty)}{' '}
                                                    <span className="text-muted-foreground text-xs">{unitLabel(line.isSqm)}</span>
                                                    {line.approvedQty !== null && line.approvedQty !== line.requestedQty && (
                                                        <RequestedHint>
                                                            {formatQty(line.requestedQty)} {unitLabel(line.requestedIsSqm)}
                                                        </RequestedHint>
                                                    )}
                                                </>
                                            )}
                                        </td>
                                        <td dir="ltr" className="p-2 text-right tabular-nums">
                                            {editable ? (
                                                <Input
                                                    type="number"
                                                    min="0"
                                                    step="0.01"
                                                    dir="ltr"
                                                    className="h-8 w-28 text-right"
                                                    placeholder="التكلفة"
                                                    value={settled.find((l) => l.id === line.id)?.unit_cost ?? ''}
                                                    onChange={(e) => setSettled(line.id, 'unit_cost', e.target.value)}
                                                />
                                            ) : (
                                                <>
                                                    {line.estimatedUnitCost === null ? '—' : formatCurrency(line.estimatedUnitCost)}
                                                    {line.approvedUnitCost !== null && line.approvedUnitCost !== line.requestedUnitCost && (
                                                        <RequestedHint>
                                                            {line.requestedUnitCost === null ? 'بلا تقدير' : formatCurrency(line.requestedUnitCost)}
                                                        </RequestedHint>
                                                    )}
                                                </>
                                            )}
                                        </td>
                                        <td dir="ltr" className="p-2 text-right tabular-nums">
                                            {formatCurrency(lineSubtotal(line))}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                            <tfoot>
                                <tr className="bg-muted/30 border-t font-semibold">
                                    <td className="p-2" colSpan={3}>
                                        الإجمالي التقديري
                                    </td>
                                    <td dir="ltr" className="p-2 text-right tabular-nums">
                                        {formatCurrency(total)}
                                    </td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>

                    {/* Task 89: approval writes stock movements that are neither edited nor deleted
                        — so they are part of the request's story, and were not shown on any screen. */}
                    {movements.length > 0 && (
                        <div className="rounded-md border">
                            <p className="bg-muted/50 text-muted-foreground border-b p-2 text-xs font-medium">
                                حركات المخزون الناتجة عن الاعتماد ({movements.length})
                            </p>
                            <ul className="divide-y text-sm">
                                {movements.map((movement) => (
                                    <li key={movement.id} className="flex flex-wrap items-center justify-between gap-2 p-2">
                                        <span>{movement.productName ?? '—'}</span>
                                        <span className="text-muted-foreground text-xs tabular-nums" dir="ltr">
                                            {formatQty(movement.qty)}
                                            {movement.unitCost !== null ? ` × ${formatCurrency(movement.unitCost)}` : ''}
                                            {movement.createdAt ? ` · ${movement.createdAt}` : ''}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}

                    {typeof approveErrors.lines === 'string' && <InputError message={approveErrors.lines} />}
                    <InputError message={approveErrors.status} />

                    {panel === 'reject' && (
                        <form id="pr-reject-form" onSubmit={reject} className="space-y-1 rounded-md border p-3">
                            <Label htmlFor="pr-reason">سبب الرفض</Label>
                            <textarea
                                id="pr-reason"
                                rows={3}
                                value={rejectForm.data.decision_reason}
                                onChange={(e: React.ChangeEvent<HTMLTextAreaElement>) => rejectForm.setData('decision_reason', e.target.value)}
                                placeholder="يُعرض السبب لمقدّم الطلب"
                                className="border-input bg-background ring-offset-background placeholder:text-muted-foreground focus-visible:ring-ring flex min-h-[80px] w-full rounded-md border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-none"
                            />
                            <InputError message={rejectForm.errors.decision_reason} />
                        </form>
                    )}

                    {panel === 'convert' && (
                        <form id="pr-convert-form" onSubmit={convert} className="grid grid-cols-1 gap-3 rounded-md border p-3 sm:grid-cols-3">
                            <div className="space-y-1">
                                <Label htmlFor="pr-supplier">المورد</Label>
                                <Select value={convertForm.data.supplier_id} onValueChange={(val) => convertForm.setData('supplier_id', val)}>
                                    <SelectTrigger id="pr-supplier">
                                        <SelectValue placeholder="اختياري" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {branchSuppliers.map((supplier) => (
                                            <SelectItem key={supplier.id} value={supplier.id.toString()}>
                                                {supplier.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <InputError message={convertForm.errors.supplier_id} />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="pr-order-date">تاريخ الأمر</Label>
                                <Input
                                    id="pr-order-date"
                                    type="date"
                                    value={convertForm.data.order_date}
                                    onChange={(e) => convertForm.setData('order_date', e.target.value)}
                                />
                                <InputError message={convertForm.errors.order_date} />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="pr-expected">التسليم المتوقع</Label>
                                <Input
                                    id="pr-expected"
                                    type="date"
                                    value={convertForm.data.expected_delivery}
                                    onChange={(e) => convertForm.setData('expected_delivery', e.target.value)}
                                />
                                <InputError message={convertForm.errors.expected_delivery} />
                            </div>
                            <p className="text-muted-foreground col-span-full text-xs">
                                تُنقل الأصناف المُعرَّفة بالمخزون فقط إلى أمر الشراء، ويُنشأ الأمر كمسودة دون أي حركة مخزون.
                            </p>
                        </form>
                    )}
                </div>

                <DialogFooter>
                    <Button type="button" variant="outline" onClick={close} disabled={processing}>
                        إغلاق
                    </Button>

                    {request.canDecide && panel !== 'convert' && (
                        <>
                            {panel === 'reject' ? (
                                <Button type="submit" form="pr-reject-form" variant="destructive" disabled={processing}>
                                    {rejectForm.processing ? 'جاري الرفض...' : 'تأكيد الرفض'}
                                </Button>
                            ) : (
                                <Button type="button" variant="destructive" onClick={() => setPanel('reject')} disabled={processing}>
                                    <X className="size-4" /> رفض
                                </Button>
                            )}
                            {panel === 'none' && (
                                <Button type="button" onClick={approve} disabled={processing || !readyToApprove}>
                                    <Check className="size-4" /> {approveForm.processing ? 'جاري الاعتماد...' : 'اعتماد وتغذية المخزون'}
                                </Button>
                            )}
                        </>
                    )}

                    {request.canConvert &&
                        (panel === 'convert' ? (
                            <Button type="submit" form="pr-convert-form" disabled={processing}>
                                {convertForm.processing ? 'جاري التحويل...' : 'تأكيد التحويل'}
                            </Button>
                        ) : (
                            <Button type="button" onClick={() => setPanel('convert')} disabled={processing}>
                                <ShoppingCart className="size-4" /> تحويل إلى أمر شراء
                            </Button>
                        ))}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
