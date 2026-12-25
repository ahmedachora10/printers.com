import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Separator } from '@/components/ui/separator';
import { Toaster } from '@/components/ui/sonner';
import AppLayout from '@/layouts/app-layout';
import { cn, formatCurrency } from '@/lib/utils';
import service from '@/routes/pos/service';
import { type BreadcrumbItem } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import { Calculator, Delete, Keyboard, ListChecks, Pin, Printer, Save } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

interface QuickService {
    id: number;
    name: string;
}

interface Props {
    services: QuickService[];
    eligibleServices: (QuickService & { isFavorite: boolean; disabledReason: string | null })[];
    defaultServiceId: number | null;
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'فاتورة سريعة', href: service.quick().url }];

const KEYS = ['7', '8', '9', '4', '5', '6', '1', '2', '3', '.', '0'];

/** Digits and one decimal point, at most two decimals — what the till accepts. */
function sanitize(value: string): string {
    const [whole, ...rest] = value.replace(/[^\d.]/g, '').split('.');
    return rest.length ? `${whole}.${rest.join('').slice(0, 2)}` : whole;
}

/**
 * Task 118: the rush-hour invoice — amount ← Enter ← send and print ← reset, without a mouse. The
 * invoice is pending like any employee's, and is sent to service.store itself, so there is no
 * second computation.
 */
export default function QuickInvoice({ services, eligibleServices, defaultServiceId }: Props) {
    const { props } = usePage<{ success?: string }>();
    const [serviceId, setServiceId] = useState<number | null>(defaultServiceId ?? services[0]?.id ?? null);
    const [amount, setAmount] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [pickerOpen, setPickerOpen] = useState(false);
    const [search, setSearch] = useState('');
    const amountRef = useRef<HTMLInputElement>(null);
    const printFrame = useRef<HTMLIFrameElement>(null);

    const focusAmount = () => amountRef.current?.focus();

    useEffect(() => {
        if (props.success) toast.success(props.success);
    }, [props.success]);

    // F1–F12 choose the service by its order on the screen, and the focus stays in the amount
    // field.
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            const match = /^F([1-9]|1[0-2])$/.exec(e.key);
            const target = match ? services[Number(match[1]) - 1] : undefined;
            if (!target) return;
            e.preventDefault();
            setServiceId(target.id);
            focusAmount();
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [services]);

    function press(key: string) {
        setAmount((a) => sanitize(key === 'back' ? a.slice(0, -1) : a + key));
        focusAmount();
    }

    function submit(print: boolean) {
        if (submitting) return;
        if (!serviceId) {
            toast.error('اختر خدمة');
            return;
        }
        if (!(Number(amount) > 0)) {
            toast.error('أدخل المبلغ');
            focusAmount();
            return;
        }

        setSubmitting(true);
        router.post(
            service.store().url,
            {
                status: 'due',
                quick: true,
                print,
                customer_id: null,
                lines: [{ branch_service_id: serviceId, qty: 1, unit_price: Number(amount), discount_pct: 0 }],
            },
            {
                preserveState: true,
                preserveScroll: true,
                onSuccess: (page) => {
                    setAmount('');
                    // The default comes back after every invoice; and without a default the last
                    // service stays.
                    if (defaultServiceId) setServiceId(defaultServiceId);
                    const printId = page.props.printInvoiceId as number | null;
                    // The existing print route in a hidden frame: it prints itself on load, and the
                    // page is neither left nor covered by a popup.
                    if (printId && printFrame.current) printFrame.current.src = service.print(printId).url;
                },
                onError: (errors) => toast.error(Object.values(errors)[0] ?? 'تعذّر حفظ الفاتورة'),
                onFinish: () => {
                    setSubmitting(false);
                    focusAmount();
                },
            },
        );
    }

    // The service invoice's own favorites (Task 76): only favorites show here.
    function toggleFavorite(id: number) {
        router.post(service.favorites.toggle(id).url, {}, { preserveState: true, preserveScroll: true });
    }

    function toggleDefault(id: number) {
        router.post(service.quick.default(id).url, {}, { preserveState: true, preserveScroll: true, onFinish: focusAmount });
    }

    const selected = services.find((s) => s.id === serviceId);
    const pickerList = eligibleServices.filter((s) => (s.name ?? '').includes(search.trim()));
    // The screen's buttons do not steal the focus from the amount field — neither by clicking nor
    // with Tab.
    const keepFocus = { tabIndex: -1, onMouseDown: (e: React.MouseEvent) => e.preventDefault() };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="نقطة البيع — فاتورة سريعة" />
            <Toaster position="top-center" richColors />

            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    submit(true);
                }}
                className="grid gap-4 p-4 lg:grid-cols-3"
            >
                {/* Main — services + amount */}
                <div className="space-y-4 lg:col-span-2">
                    <Card>
                        <CardHeader className="flex-row items-center justify-between space-y-0 pb-3">
                            <CardTitle className="text-base">الخدمات</CardTitle>
                            <Button type="button" variant="outline" size="sm" {...keepFocus} onClick={() => setPickerOpen(true)}>
                                <ListChecks className="size-4" /> اختيار الخدمات
                            </Button>
                        </CardHeader>
                        <CardContent>
                            {services.length === 0 ? (
                                <p className="text-muted-foreground p-3 text-center text-sm">لا توجد خدمات بسعر القطعة متاحة للفاتورة السريعة في فرعك.</p>
                            ) : (
                                <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                                    {services.map((s, i) => {
                                        const isDefault = defaultServiceId === s.id;
                                        return (
                                            <div key={s.id} className="relative">
                                                <button
                                                    type="button"
                                                    {...keepFocus}
                                                    onClick={() => setServiceId(s.id)}
                                                    className={cn(
                                                        'flex w-full flex-col items-start gap-1 rounded-lg border p-3 pe-9 text-right text-sm transition',
                                                        serviceId === s.id ? 'border-primary bg-primary/10 ring-primary ring-1' : 'hover:bg-accent',
                                                    )}
                                                >
                                                    <span className="line-clamp-2 font-medium">{s.name}</span>
                                                    <span className="text-muted-foreground text-xs" dir="ltr">
                                                        F{i + 1}
                                                    </span>
                                                </button>
                                                <button
                                                    type="button"
                                                    {...keepFocus}
                                                    onClick={() => toggleDefault(s.id)}
                                                    title={isDefault ? 'إلغاء الخدمة الافتراضية' : 'تعيين كخدمة افتراضية'}
                                                    aria-label={isDefault ? 'إلغاء الخدمة الافتراضية' : 'تعيين كخدمة افتراضية'}
                                                    aria-pressed={isDefault}
                                                    className="text-muted-foreground absolute end-1.5 top-1.5 rounded-md p-1.5 transition hover:text-amber-500"
                                                >
                                                    <Pin className={cn('size-3.5', isDefault && 'fill-amber-400 text-amber-400')} />
                                                </button>
                                            </div>
                                        );
                                    })}
                                </div>
                            )}
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader className="pb-3">
                            <CardTitle className="flex items-center gap-2 text-base">
                                <Calculator className="size-4" /> المبلغ
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="mx-auto w-full max-w-sm space-y-3">
                            <div className="space-y-1">
                                <Label htmlFor="quick-amount" className="text-muted-foreground text-xs">
                                    المبلغ شامل الضريبة (ر.س)
                                </Label>
                                <Input
                                    id="quick-amount"
                                    ref={amountRef}
                                    autoFocus
                                    dir="ltr"
                                    inputMode="decimal"
                                    autoComplete="off"
                                    value={amount}
                                    onChange={(e) => setAmount(sanitize(e.target.value))}
                                    placeholder="0.00"
                                    className="h-14 text-center text-2xl font-bold tabular-nums"
                                />
                            </div>

                            <div dir="ltr" className="grid grid-cols-3 gap-2">
                                {KEYS.map((k) => (
                                    <Button key={k} type="button" variant="outline" {...keepFocus} onClick={() => press(k)} className="h-12 text-lg">
                                        {k}
                                    </Button>
                                ))}
                                <Button type="button" variant="outline" {...keepFocus} onClick={() => press('back')} className="h-12" aria-label="حذف">
                                    <Delete className="size-5" />
                                </Button>
                            </div>
                        </CardContent>
                    </Card>
                </div>

                {/* Sidebar — status, summary, actions */}
                <div className="space-y-4 lg:col-span-1">
                    <Card>
                        <CardHeader className="pb-3">
                            <CardTitle className="text-base">حالة الفاتورة</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <div className="rounded-md border border-amber-500/40 bg-amber-500/10 p-3 text-sm text-amber-700 dark:text-amber-400">
                                تُحفظ الفاتورة كـ <span className="font-semibold">معلقة</span> ليراجعها المحاسب ويعتمد الدفع.
                            </div>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader className="pb-3">
                            <CardTitle className="text-base">ملخص الفاتورة</CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-2 text-sm">
                            <div className="flex items-center justify-between gap-2">
                                <span className="text-muted-foreground">الخدمة</span>
                                <span className="font-medium">{selected?.name ?? '—'}</span>
                            </div>
                            <div className="flex items-center justify-between gap-2">
                                <span className="text-muted-foreground">العميل</span>
                                <span>عميل عابر</span>
                            </div>
                            <Separator />
                            <div className="flex items-center justify-between gap-2 text-base font-bold">
                                <span>الإجمالي</span>
                                <span>{formatCurrency(Number(amount) || 0)}</span>
                            </div>
                        </CardContent>
                    </Card>

                    {/* Actions */}
                    <div className="space-y-2">
                        <Button type="button" className="w-full" disabled={submitting} onClick={() => submit(false)}>
                            <Save className="size-4" /> إرسال الفاتورة
                        </Button>
                        <Button type="submit" variant="outline" className="w-full" disabled={submitting}>
                            <Printer className="size-4" /> إرسال وطباعة الفاتورة
                        </Button>
                    </div>

                    <div className="text-muted-foreground flex items-start gap-2 text-xs">
                        <Keyboard className="mt-0.5 size-4 shrink-0" />
                        <span>
                            <span dir="ltr">Enter</span> = إرسال وطباعة · <span dir="ltr">F1–F8</span> لاختيار الخدمة · الدبوس يثبّت الخدمة الافتراضية
                        </span>
                    </div>
                </div>
            </form>

            <Dialog open={pickerOpen} onOpenChange={setPickerOpen}>
                <DialogContent
                    className="max-h-[85vh] overflow-y-auto sm:max-w-md"
                    onCloseAutoFocus={(e) => {
                        e.preventDefault();
                        focusAmount();
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>اختيار الخدمات</DialogTitle>
                        <DialogDescription>الخدمات المختارة تُضاف إلى المفضلة وتظهر وحدها في الفاتورة السريعة (حتى 12).</DialogDescription>
                    </DialogHeader>
                    <Input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="ابحث باسم الخدمة..." autoFocus />
                    <div className="space-y-1">
                        {pickerList.length === 0 && <p className="text-muted-foreground p-3 text-center text-sm">لا توجد خدمة بهذا الاسم.</p>}
                        {pickerList.map((s) => (
                            <label
                                key={s.id}
                                className={cn(
                                    'flex items-center gap-3 rounded-md p-2 text-sm',
                                    s.disabledReason ? 'cursor-not-allowed opacity-60' : 'hover:bg-accent cursor-pointer',
                                )}
                            >
                                <Checkbox checked={s.isFavorite} disabled={!!s.disabledReason} onCheckedChange={() => toggleFavorite(s.id)} />
                                <span>
                                    {s.name}
                                    {s.disabledReason && <span className="text-muted-foreground block text-xs">{s.disabledReason}</span>}
                                </span>
                            </label>
                        ))}
                    </div>
                </DialogContent>
            </Dialog>

            <iframe
                ref={printFrame}
                title="طباعة الفاتورة"
                // Not display:none — some browsers print a hidden frame as a blank page.
                className="pointer-events-none fixed bottom-0 left-0 size-px opacity-0"
                onLoad={() => {
                    const win = printFrame.current?.contentWindow;
                    if (win) win.onafterprint = focusAmount;
                }}
            />
        </AppLayout>
    );
}

