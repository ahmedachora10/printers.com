import CommissionRateInput, { rateFrom, ratePayload, type RateValue } from '@/components/commission-rate-input';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import employeeCommissions from '@/routes/branch-services/employee-commissions';
import { useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';

export interface BranchEmployee {
    id: number;
    name: string;
}

export interface EmployeeCommission {
    userId: number;
    commissionPct: number;
    /** مبلغٌ ثابت للوحدة بدل النسبة — null = نسبة */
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
    const { transform, put, processing } = useForm({});

    // Re-seed the inputs whenever a different service's editor is opened.
    useEffect(() => {
        if (open) setRates(buildRates(employees, current));
    }, [open, branchServiceId, employees, current]);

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

                <div className="flex-1 space-y-2 overflow-y-auto py-2 pe-1">
                    {employees.length === 0 ? (
                        <p className="text-muted-foreground py-8 text-center text-sm">لا يوجد موظفون في هذا الفرع.</p>
                    ) : (
                        employees.map((e) => (
                            <div key={e.id} className="bg-card flex items-center justify-between gap-3 rounded-lg border px-3 py-2">
                                <span className="min-w-0 truncate text-sm font-medium">{e.name}</span>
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
