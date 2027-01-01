import { SelectAllCheckbox, SelectableName } from '@/components/bulk-select';
import CommissionRateInput, { rateFrom, ratePayload, type RateValue } from '@/components/commission-rate-input';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import employeeCommissions from '@/routes/branch-services/employee-commissions';
import { useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';

export interface BranchEmployee {
    id: number;
    name: string;
    /** Their base commission (users.base_commission_pct) — Task 277. */
    baseCommissionPct?: number;
}

export interface EmployeeCommission {
    userId: number;
    commissionPct: number;
    /** A fixed amount per unit instead of the percentage — null = percentage */
    commissionAmount?: number | null;
}

interface Props {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    branchServiceId: number | null;
    serviceName: string;
    employees: BranchEmployee[];
    /** Existing per-employee rates for the selected service. */
    current: EmployeeCommission[];
}

// Empty value means "no rate" — the employee earns 0% commission for the service.
type RateMap = Record<number, RateValue>;

function buildRates(employees: BranchEmployee[], current: EmployeeCommission[]): RateMap {
    const byUser = new Map(current.map((c) => [c.userId, c]));
    return Object.fromEntries(employees.map((e) => [e.id, rateFrom(byUser.get(e.id)?.commissionPct, byUser.get(e.id)?.commissionAmount)]));
}

export default function BranchServiceEmployeesModal({ open, onOpenChange, branchServiceId, serviceName, employees, current }: Props) {
    const [rates, setRates] = useState<RateMap>(() => buildRates(employees, current));
    // Task 277: bulk edit — a single value (percentage or amount) for the selected employees.
    const [selected, setSelected] = useState<number[]>([]);
    const [bulk, setBulk] = useState<RateValue>(rateFrom(null, null));
    const { transform, put, processing } = useForm({});

    // Re-seed the inputs whenever a different service's editor is opened.
    useEffect(() => {
        if (open) {
            setRates(buildRates(employees, current));
            setSelected([]);
        }
    }, [open, branchServiceId, employees, current]);

    // Replaces what is there, zero and fixed amounts included: the selected employees, or everyone
    // when none is selected. Nothing is stored before "save".
    const fillBase = () =>
        setRates((p) => ({
            ...p,
            ...Object.fromEntries(
                employees.filter((e) => !selected.length || selected.includes(e.id)).map((e) => [e.id, rateFrom(e.baseCommissionPct ?? 0, null)]),
            ),
        }));

    function handleSave() {
        if (branchServiceId === null) return;

        transform(() => ({
            commissions: employees.map((e) => ({ user_id: e.id, ...ratePayload(rates[e.id]) })),
        }));

        put(employeeCommissions.update(branchServiceId).url, {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
        });
    }

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="flex max-h-[90vh] flex-col sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>عمولات الموظفين: {serviceName}</DialogTitle>
                    <DialogDescription>نسبة كل موظف أو مبلغٌ ثابت لكل وحدة (اضغط % للتبديل). الموظف بدون قيمة يحصل على عمولة 0%.</DialogDescription>
                </DialogHeader>

                {employees.length > 0 && (
                    <div className="flex flex-wrap items-center gap-2 rounded-lg border border-dashed p-2">
                        <SelectAllCheckbox ids={employees.map((e) => e.id)} selected={selected} setSelected={setSelected} />
                        <CommissionRateInput rate={bulk} onChange={setBulk} label="القيمة للمحدَّدين" />
                        <Button
                            size="sm"
                            variant="secondary"
                            disabled={!selected.length || !bulk.value.trim()}
                            onClick={() => setRates((p) => ({ ...p, ...Object.fromEntries(selected.map((id) => [id, bulk])) }))}
                        >
                            تطبيق على المحدَّدين ({selected.length})
                        </Button>
                        <Button size="sm" variant="outline" className="ms-auto" onClick={fillBase}>
                            جلب العمولات الأساسية ({selected.length || 'الكل'})
                        </Button>
                    </div>
                )}

                <div className="flex-1 space-y-2 overflow-y-auto py-2 pe-1">
                    {employees.length === 0 ? (
                        <p className="text-muted-foreground py-8 text-center text-sm">لا يوجد موظفون في هذا الفرع.</p>
                    ) : (
                        employees.map((e) => (
                            <div key={e.id} className="bg-card flex items-center justify-between gap-3 rounded-lg border px-3 py-2">
                                <SelectableName id={e.id} name={e.name} selected={selected} setSelected={setSelected} />
                                <CommissionRateInput
                                    rate={rates[e.id] ?? rateFrom(null, null)}
                                    onChange={(next) => setRates((prev) => ({ ...prev, [e.id]: next }))}
                                    label={`عمولة ${e.name}`}
                                />
                            </div>
                        ))
                    )}
                </div>

                <DialogFooter>
                    <Button variant="outline" onClick={() => onOpenChange(false)} disabled={processing}>
                        إلغاء
                    </Button>
                    <Button onClick={handleSave} disabled={processing || employees.length === 0}>
                        {processing ? 'جاري الحفظ...' : 'حفظ'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
