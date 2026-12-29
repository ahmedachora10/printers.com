import { TablePagination } from '@/components/data-table';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Combobox } from '@/components/ui/combobox';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import { formatQty } from '@/lib/utils';
import inventory from '@/routes/inventory';
import stockTransfers from '@/routes/inventory/stock-transfers';
import { type BreadcrumbItem } from '@/types';
import { router, useForm } from '@inertiajs/react';
import { Plus, Trash2, X } from 'lucide-react';
import { useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'المستودع', href: inventory.products.index().url },
    { title: 'النقل بين الفروع', href: inventory.stockTransfers.index().url },
];

interface Line {
    id: number;
    name: string | null;
    sku: string | null;
    available: number;
    requestedQty: number;
    shippedQty: number | null;
    receivedQty: number | null;
    lostQty: number;
    note: string | null;
}

interface Transfer {
    id: number;
    number: string;
    fromBranchName: string | null;
    toBranchName: string | null;
    status: 'requested' | 'in_transit' | 'received' | 'rejected' | 'cancelled';
    statusLabel: string;
    notes: string | null;
    requestedByName: string | null;
    requestedAt: string | null;
    shippedByName: string | null;
    shippedAt: string | null;
    rejectedByName: string | null;
    rejectedAt: string | null;
    rejectionReason: string | null;
    receivedByName: string | null;
    receivedAt: string | null;
    cancelledAt: string | null;
    lines: Line[];
    canShip: boolean;
    canReceive: boolean;
    canCancel: boolean;
}

interface SourceProduct {
    id: number;
    name: string;
    sku: string;
    masterId: number;
    available: number;
}

interface Props {
    transfers: { data: Transfer[]; meta: Record<string, unknown> };
    branches: { id: number; name: string }[];
    myBranchId: number | null;
    canCreate: boolean;
    statuses: { value: string; label: string }[];
    sourceProducts?: SourceProduct[];
    /** Task 267: the item's name when transfers are filtered by it (from the balance cell) */
    masterName: string | null;
    filters: { status?: string; branch?: string; master?: string; request_master?: string };
}

const STATUS_STYLE: Record<Transfer['status'], string> = {
    requested: 'border-amber-200 bg-amber-50 text-amber-700',
    in_transit: 'border-sky-200 bg-sky-50 text-sky-700',
    received: 'border-green-200 bg-green-50 text-green-700',
    rejected: 'border-red-200 bg-red-50 text-red-700',
    cancelled: 'border-border bg-muted text-muted-foreground',
};

/**
 * Transfers between branches (answers of 10 December): the receiver requests ← the sender approves
 * and hands over (in transit) ← the receiver approves what arrived. The super admin sees everything
 * and the log of every step.
 */
export default function StockTransfersIndex({ transfers, branches, myBranchId, canCreate, statuses, sourceProducts, masterName, filters }: Props) {
    // Task 267: "request a transfer to my branch" from the balance cell opens the request with its
    // item.
    const [creating, setCreating] = useState(canCreate && !!filters.request_master);
    const [shipping, setShipping] = useState<Transfer | null>(null);
    const [rejecting, setRejecting] = useState<Transfer | null>(null);
    const [receiving, setReceiving] = useState<Transfer | null>(null);

    const filter = (key: string, value: string) =>
        router.get(
            inventory.stockTransfers.index().url,
            { ...filters, [key]: value === 'all' ? undefined : value },
            { preserveState: true, replace: true },
        );

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="space-y-4 p-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h1 className="text-2xl font-bold">النقل بين الفروع</h1>
                    <div className="flex flex-wrap gap-2">
                        <Select value={filters.status ?? 'all'} onValueChange={(v) => filter('status', v)}>
                            <SelectTrigger className="w-40">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">كل الحالات</SelectItem>
                                {statuses.map((s) => (
                                    <SelectItem key={s.value} value={s.value}>
                                        {s.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {myBranchId === null && (
                            <Select value={filters.branch ?? 'all'} onValueChange={(v) => filter('branch', v)}>
                                <SelectTrigger className="w-40">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">كل الفروع</SelectItem>
                                    {branches.map((b) => (
                                        <SelectItem key={b.id} value={String(b.id)}>
                                            {b.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        )}
                        {canCreate && (
                            <Button size="sm" onClick={() => setCreating(true)}>
                                <Plus className="size-4" /> طلب نقل
                            </Button>
                        )}
                    </div>
                </div>

                {masterName && (
                    <Badge variant="outline" className="gap-1.5 py-1">
                        الصنف: {masterName}
                        <button type="button" onClick={() => filter('master', 'all')} aria-label="إلغاء تصفية الصنف">
                            <X className="size-3" />
                        </button>
                    </Badge>
                )}

                {transfers.data.length === 0 && <p className="text-muted-foreground py-10 text-center">لا توجد عمليات نقل</p>}

                {transfers.data.map((t) => (
                    <div key={t.id} className="space-y-3 rounded-lg border p-4">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div className="flex items-center gap-3">
                                <span className="font-mono text-sm font-semibold">{t.number}</span>
                                <span className="text-sm">
                                    من <b>{t.fromBranchName}</b> إلى <b>{t.toBranchName}</b>
                                </span>
                                <Badge variant="outline" className={STATUS_STYLE[t.status]}>
                                    {t.statusLabel}
                                </Badge>
                            </div>
                            <div className="flex gap-2">
                                {t.canShip && (
                                    <>
                                        <Button size="sm" onClick={() => setShipping(t)}>
                                            اعتماد وتسليم
                                        </Button>
                                        <Button size="sm" variant="outline" className="text-destructive" onClick={() => setRejecting(t)}>
                                            رفض
                                        </Button>
                                    </>
                                )}
                                {t.canReceive && (
                                    <Button size="sm" onClick={() => setReceiving(t)}>
                                        اعتماد الاستلام
                                    </Button>
                                )}
                                {t.canCancel && (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() => router.post(stockTransfers.cancel(t.id).url, {}, { preserveScroll: true })}
                                    >
                                        إلغاء الطلب
                                    </Button>
                                )}
                            </div>
                        </div>

                        {/* The log: who did what and when. */}
                        <div className="text-muted-foreground flex flex-wrap gap-x-6 gap-y-1 text-xs">
                            <span>
                                طلب: {t.requestedByName} — {t.requestedAt}
                            </span>
                            {t.shippedAt && (
                                <span>
                                    سلّم: {t.shippedByName} — {t.shippedAt}
                                </span>
                            )}
                            {t.receivedAt && (
                                <span>
                                    استلم: {t.receivedByName} — {t.receivedAt}
                                </span>
                            )}
                            {t.rejectedAt && (
                                <span className="text-red-700">
                                    رفض: {t.rejectedByName} — {t.rejectedAt} — {t.rejectionReason}
                                </span>
                            )}
                            {t.cancelledAt && <span>أُلغي: {t.cancelledAt}</span>}
                        </div>
                        {t.notes && <p className="text-sm">{t.notes}</p>}

                        <table className="w-full text-sm">
                            <thead className="text-muted-foreground text-xs">
                                <tr>
                                    <th className="py-1 text-start">الصنف</th>
                                    <th className="text-start">المطلوب</th>
                                    <th className="text-start">المسلَّم</th>
                                    <th className="text-start">المستلَم</th>
                                    <th className="text-start">النقص</th>
                                    <th className="text-start">ملاحظة</th>
                                </tr>
                            </thead>
                            <tbody>
                                {t.lines.map((l) => (
                                    <tr key={l.id} className="border-t">
                                        <td className="py-1.5">
                                            {l.name} <span className="text-muted-foreground font-mono text-xs">{l.sku}</span>
                                        </td>
                                        <td>{formatQty(l.requestedQty)}</td>
                                        <td>{l.shippedQty !== null ? formatQty(l.shippedQty) : '—'}</td>
                                        <td>{l.receivedQty !== null ? formatQty(l.receivedQty) : '—'}</td>
                                        <td className={l.lostQty > 0 ? 'font-semibold text-red-600' : ''}>
                                            {l.lostQty > 0 ? formatQty(l.lostQty) : '—'}
                                        </td>
                                        <td className="text-muted-foreground">{l.note ?? ''}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                ))}

                <TablePagination
                    currentPage={transfers.meta.current_page as number}
                    totalPages={transfers.meta.last_page as number}
                    totalItems={transfers.meta.total as number}
                    from={transfers.meta.from as number}
                    to={transfers.meta.to as number}
                    onPageChange={(page) => router.reload({ data: { page } })}
                />
            </div>

            {creating && (
                <CreateDialog
                    branches={branches.filter((b) => b.id !== myBranchId)}
                    sourceProducts={sourceProducts ?? []}
                    masterId={Number(filters.request_master) || null}
                    onClose={() => setCreating(false)}
                />
            )}
            {shipping && <QuantitiesDialog mode="ship" transfer={shipping} onClose={() => setShipping(null)} />}
            {receiving && <QuantitiesDialog mode="receive" transfer={receiving} onClose={() => setReceiving(null)} />}
            {rejecting && <RejectDialog transfer={rejecting} onClose={() => setRejecting(null)} />}
        </AppLayout>
    );
}

function CreateDialog({
    branches,
    sourceProducts,
    masterId,
    onClose,
}: {
    branches: { id: number; name: string }[];
    sourceProducts: SourceProduct[];
    masterId: number | null;
    onClose: () => void;
}) {
    const form = useForm<{ from_branch_id: string; notes: string; lines: { product_id: string; qty: string }[] }>({
        from_branch_id: '',
        notes: '',
        lines: [{ product_id: '', qty: '' }],
    });
    const errors = form.errors as Record<string, string>;

    function pickBranch(id: string) {
        form.setData({ ...form.data, from_branch_id: id, lines: [{ product_id: '', qty: '' }] });
        router.reload({
            only: ['sourceProducts'],
            data: { from_branch: id },
            // Task 267: the balance cell's item is selected automatically when the sending branch's
            // items arrive.
            onSuccess: (page) => {
                const match = masterId && (page.props.sourceProducts as SourceProduct[]).find((p) => p.masterId === masterId);
                if (match) form.setData('lines', [{ product_id: String(match.id), qty: '' }]);
            },
        });
    }

    const setLine = (i: number, patch: Partial<{ product_id: string; qty: string }>) =>
        form.setData(
            'lines',
            form.data.lines.map((l, j) => (j === i ? { ...l, ...patch } : l)),
        );

    function submit(e: React.FormEvent) {
        e.preventDefault();
        form.post(stockTransfers.store().url, { preserveScroll: true, onSuccess: onClose });
    }

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>طلب نقل إلى فرعي</DialogTitle>
                </DialogHeader>
                <form id="transfer-form" onSubmit={submit} className="space-y-3">
                    <div className="space-y-1">
                        <Label>من فرع</Label>
                        <Select value={form.data.from_branch_id} onValueChange={pickBranch}>
                            <SelectTrigger>
                                <SelectValue placeholder="اختر الفرع المرسل" />
                            </SelectTrigger>
                            <SelectContent>
                                {branches.map((b) => (
                                    <SelectItem key={b.id} value={String(b.id)}>
                                        {b.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <InputError message={errors.from_branch_id} />
                        <p className="text-muted-foreground text-xs">تظهر الأصناف المربوطة بفرعك فقط — لربط صنف جديد تواصل مع مدير النظام.</p>
                    </div>

                    {form.data.from_branch_id &&
                        form.data.lines.map((line, i) => {
                            const picked = sourceProducts.find((p) => String(p.id) === line.product_id);

                            return (
                                <div key={i} className="grid grid-cols-[minmax(0,1fr)_7rem_auto] items-start gap-2">
                                    <div>
                                        <Combobox
                                            inline
                                            options={sourceProducts.map((p) => ({
                                                value: String(p.id),
                                                label: `${p.name} (${p.sku}) — متوفر ${formatQty(p.available)}`,
                                            }))}
                                            value={line.product_id}
                                            onChange={(v) => setLine(i, { product_id: v })}
                                            placeholder="الصنف"
                                            searchPlaceholder="ابحث بالاسم أو الرمز..."
                                            triggerClassName="w-full"
                                        />
                                        <InputError message={errors[`lines.${i}.product_id`]} />
                                    </div>
                                    <div>
                                        <Input
                                            type="number"
                                            min="0"
                                            max={picked?.available}
                                            step="0.01"
                                            dir="ltr"
                                            placeholder={picked ? formatQty(picked.available) : 'الكمية'}
                                            value={line.qty}
                                            onChange={(e) => setLine(i, { qty: e.target.value })}
                                        />
                                        <InputError
                                            message={
                                                picked && Number(line.qty) > picked.available
                                                    ? `المتوفر ${formatQty(picked.available)} فقط.`
                                                    : errors[`lines.${i}.qty`]
                                            }
                                        />
                                    </div>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        disabled={form.data.lines.length === 1}
                                        onClick={() =>
                                            form.setData(
                                                'lines',
                                                form.data.lines.filter((_, j) => j !== i),
                                            )
                                        }
                                    >
                                        <Trash2 className="size-4" />
                                    </Button>
                                </div>
                            );
                        })}

                    {form.data.from_branch_id && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => form.setData('lines', [...form.data.lines, { product_id: '', qty: '' }])}
                        >
                            <Plus className="size-4" /> صنف آخر
                        </Button>
                    )}
                    <InputError message={errors.lines} />

                    <div className="space-y-1">
                        <Label>ملاحظات</Label>
                        <Input value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} />
                    </div>
                </form>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        إلغاء
                    </Button>
                    <Button type="submit" form="transfer-form" disabled={form.processing || !form.data.from_branch_id}>
                        إرسال الطلب
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/**
 * Handing over (what is available) and receiving (what arrived, with a shortage's reason) — one
 * dialog with a table of quantities.
 */
function QuantitiesDialog({ mode, transfer, onClose }: { mode: 'ship' | 'receive'; transfer: Transfer; onClose: () => void }) {
    const ship = mode === 'ship';
    const form = useForm({
        lines: transfer.lines.map((l) => ({
            id: l.id,
            qty: String(ship ? Math.min(l.requestedQty, Math.max(l.available, 0)) : (l.shippedQty ?? 0)),
            note: '',
        })),
    });
    const errors = form.errors as Record<string, string>;

    form.transform((d) => ({
        lines: d.lines.map((l) => (ship ? { id: l.id, shipped_qty: l.qty } : { id: l.id, received_qty: l.qty, note: l.note })),
    }));

    function submit(e: React.FormEvent) {
        e.preventDefault();
        const url = ship ? stockTransfers.ship(transfer.id).url : stockTransfers.receive(transfer.id).url;
        form.post(url, { preserveScroll: true, onSuccess: onClose });
    }

    const setLine = (i: number, patch: Partial<{ qty: string; note: string }>) =>
        form.setData(
            'lines',
            form.data.lines.map((l, j) => (j === i ? { ...l, ...patch } : l)),
        );

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>
                        {ship ? 'اعتماد وتسليم' : 'اعتماد الاستلام'} — {transfer.number}
                    </DialogTitle>
                </DialogHeader>
                <p className="text-muted-foreground text-sm">
                    {ship
                        ? 'عدّل الكميات حسب المتوفر — تخرج من مخزون فرعك وتصير «قيد النقل» حتى يعتمد المستلم.'
                        : 'اكتب ما وصل فعلاً — يدخل مخزون فرعك، والنقص يُقيَّد هالكاً بسببه.'}
                </p>
                <form id="qty-form" onSubmit={submit} className="space-y-2">
                    {transfer.lines.map((line, i) => {
                        const max = ship ? line.requestedQty : (line.shippedQty ?? 0);
                        const short = !ship && Number(form.data.lines[i].qty) < max;

                        return (
                            <div key={line.id} className="grid grid-cols-[1fr_7rem_1fr] items-start gap-2">
                                <span className="pt-2 text-sm">
                                    {line.name}
                                    <span className="text-muted-foreground block text-xs">
                                        {ship
                                            ? `مطلوب ${formatQty(line.requestedQty)} — متوفر ${formatQty(line.available)}`
                                            : `مسلَّم ${formatQty(max)}`}
                                    </span>
                                </span>
                                <Input
                                    type="number"
                                    min="0"
                                    max={max}
                                    step="0.01"
                                    dir="ltr"
                                    value={form.data.lines[i].qty}
                                    onChange={(e) => setLine(i, { qty: e.target.value })}
                                />
                                <div>
                                    {short && (
                                        <Input
                                            placeholder="سبب النقص (فقد، تلف…)"
                                            value={form.data.lines[i].note}
                                            onChange={(e) => setLine(i, { note: e.target.value })}
                                        />
                                    )}
                                    <InputError message={errors[`lines.${line.id}`]} />
                                </div>
                            </div>
                        );
                    })}
                    <InputError message={errors.lines} />
                </form>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        إلغاء
                    </Button>
                    <Button type="submit" form="qty-form" disabled={form.processing}>
                        {ship ? 'تسليم' : 'اعتماد الاستلام'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function RejectDialog({ transfer, onClose }: { transfer: Transfer; onClose: () => void }) {
    const form = useForm({ reason: '' });

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>رفض {transfer.number}</DialogTitle>
                </DialogHeader>
                <Input placeholder="سبب الرفض" value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} />
                <InputError message={form.errors.reason} />
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        إلغاء
                    </Button>
                    <Button
                        variant="destructive"
                        disabled={form.processing}
                        onClick={() => form.post(stockTransfers.reject(transfer.id).url, { preserveScroll: true, onSuccess: onClose })}
                    >
                        رفض الطلب
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
