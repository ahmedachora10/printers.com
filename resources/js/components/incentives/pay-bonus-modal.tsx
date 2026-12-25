import { pay } from '@/actions/App/Http/Controllers/IncentiveController';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatCurrency, todayIso } from '@/lib/utils';
import { type IncentivePlan } from '@/types/incentive';
import { useForm } from '@inertiajs/react';
import { useEffect } from 'react';
import InputError from '../input-error';

interface Props {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    plan: IncentivePlan | null;
}

export default function PayBonusModal({ open, onOpenChange, plan }: Props) {
    const { data, setData, post, processing, errors, reset } = useForm({ paid_at: todayIso(), notes: '' });
    // Task 230: the one paid is always the highest reached tier.
    const tier = plan?.reachedTier ?? 1;
    const paidTier = plan?.tiers[tier - 1];

    useEffect(() => {
        reset();
    }, [plan, open]);

    function handleSubmit(e: React.FormEvent) {
        e.preventDefault();
        if (!plan) return;
        post(pay.url(plan), {
            preserveScroll: true,
            onSuccess: () => {
                onOpenChange(false);
                reset();
            },
        });
    }

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>صرف المكافأة — {plan?.userName}</DialogTitle>
                </DialogHeader>

                <form id="pay-bonus-form" onSubmit={handleSubmit} className="space-y-4 py-2">
                    <div className="bg-muted/40 space-y-2 rounded-lg border px-4 py-3 text-sm">
                        <div className="flex justify-between">
                            <span className="text-muted-foreground">الفترة</span>
                            <span className="tabular-nums" dir="ltr">
                                {plan?.periodLabel}
                            </span>
                        </div>
                        {/* The target next to the achieved amount: the percentage is measured on the target (Task 73), so the payer sees where the number came from. */}
                        {/* One with tiers: the paid tier's threshold is what the percentage is measured on (Task 105). */}
                        <div className="flex justify-between">
                            <span className="text-muted-foreground">
                                {plan && plan.tiers.length > 1 ? `الشريحة ${tier} من ${plan.tiers.length}` : 'الهدف'}
                            </span>
                            <span className="tabular-nums">{formatCurrency(paidTier?.threshold ?? 0)}</span>
                        </div>
                        <div className="flex justify-between">
                            <span className="text-muted-foreground">المبيعات المحققة</span>
                            <span className="tabular-nums">{formatCurrency(plan?.achievedAmount ?? 0)}</span>
                        </div>
                        {/* Task 230: the tier's bonus minus what was paid before it for lower tiers. */}
                        {!!plan?.paidAmount && (
                            <>
                                <div className="flex justify-between">
                                    <span className="text-muted-foreground">مكافأة الشريحة</span>
                                    <span className="tabular-nums">{formatCurrency(paidTier?.bonus ?? 0)}</span>
                                </div>
                                <div className="flex justify-between">
                                    <span className="text-muted-foreground">صُرف سابقاً</span>
                                    <span className="tabular-nums">− {formatCurrency(plan.paidAmount)}</span>
                                </div>
                            </>
                        )}
                        {!!plan?.carrySettled && (
                            <div className="flex justify-between">
                                <span className="text-muted-foreground">
                                    {plan.carrySettled > 0 ? 'خُصم سابقاً من هذه المكافأة' : 'استُوفي من مكافأة لاحقة'}
                                </span>
                                <span className="tabular-nums">
                                    {plan.carrySettled > 0 ? '−' : '+'} {formatCurrency(Math.abs(plan.carrySettled))}
                                </span>
                            </div>
                        )}
                        <div className="flex justify-between border-t pt-2 font-semibold">
                            <span>قيمة المكافأة</span>
                            <span className="tabular-nums">{formatCurrency(plan?.payableNow ?? 0)}</span>
                        </div>
                        {!!plan?.carryDeduction && (
                            <>
                                <div className="text-destructive flex justify-between">
                                    <span>خصم فرق مكافأة سابقة (تعديل مرتجع بعد الصرف)</span>
                                    <span className="tabular-nums">− {formatCurrency(plan.carryDeduction)}</span>
                                </div>
                                <div className="flex justify-between border-t pt-2 font-semibold">
                                    <span>الصافي للصرف</span>
                                    <span className="tabular-nums">{formatCurrency(plan.payableNow - plan.carryDeduction)}</span>
                                </div>
                            </>
                        )}
                    </div>

                    {/* Task 252: the payment date — today by default, and not before the plan's month. */}
                    <div className="space-y-1">
                        <Label htmlFor="bonus-paid-at">تاريخ الصرف</Label>
                        <Input
                            id="bonus-paid-at"
                            type="date"
                            value={data.paid_at}
                            min={plan ? `${plan.periodYear}-${String(plan.periodMonth).padStart(2, '0')}-01` : undefined}
                            max={todayIso()}
                            onChange={(e) => setData('paid_at', e.target.value)}
                            dir="ltr"
                        />
                        <InputError message={errors.paid_at} />
                    </div>

                    <div className="space-y-1">
                        <Label htmlFor="bonus-notes">ملاحظات</Label>
                        <textarea
                            id="bonus-notes"
                            rows={2}
                            value={data.notes}
                            onChange={(e: React.ChangeEvent<HTMLTextAreaElement>) => setData('notes', e.target.value)}
                            placeholder="اختياري"
                            className="border-input bg-background ring-offset-background placeholder:text-muted-foreground focus-visible:ring-ring flex min-h-[64px] w-full rounded-md border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50"
                        />
                        <InputError message={errors.notes} />
                        <InputError message={(errors as Record<string, string>).incentive_plan_id} />
                    </div>
                </form>

                <DialogFooter>
                    <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={processing}>
                        إلغاء
                    </Button>
                    <Button type="submit" form="pay-bonus-form" disabled={processing}>
                        {processing ? 'جاري الصرف...' : 'تأكيد الصرف'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
