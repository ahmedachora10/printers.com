import { AgentCommissionTypeSelect } from '@/components/branch-services/branch-service-agents-modal';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import agentCommissions from '@/routes/users/agent-commissions';
import { type LineAgentCommissionType } from '@/types/pos';
import { type ManagedUser } from '@/types/user';
import { useForm } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useEffect, useState } from 'react';

interface AgentServiceCommission {
    branchServiceId: number;
    branchName: string | null;
    serviceName: string;
    /** A service by the square/linear meter — only it accepts "per measuring unit" */
    measured: boolean;
    isProduct: boolean;
    type: LineAgentCommissionType | null;
    value: number | null;
}

// Type '' = no setting — the employee types the commission by hand in the POS.
type Term = { type: LineAgentCommissionType | ''; value: string };

interface Props {
    user: ManagedUser | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}

/**
 * The agent's commission on each service in their branches — along the lines of the employee's
 * service commissions, and the same table (agent_services) the agents dialog writes on the services
 * page.
 */
export default function AgentServiceCommissionsModal({ user, open, onOpenChange }: Props) {
    const [services, setServices] = useState<AgentServiceCommission[] | null>(null);
    const [terms, setTerms] = useState<Record<number, Term>>({});
    const [selected, setSelected] = useState<Set<number>>(() => new Set());
    const [bulk, setBulk] = useState<Term>({ type: 'percentage', value: '' });
    const [search, setSearch] = useState('');
    const { transform, put, processing, errors } = useForm({});

    useEffect(() => {
        if (!open || !user) return;

        let cancelled = false;
        setServices(null);
        setSelected(new Set());
        setSearch('');

        fetch(agentCommissions.show(user.id).url, { headers: { Accept: 'application/json' } })
            .then((res) => res.json())
            .then((data) => {
                if (cancelled) return;
                const rows: AgentServiceCommission[] = data.agentCommissions ?? [];
                setServices(rows);
                setTerms(
                    Object.fromEntries(rows.map((s) => [s.branchServiceId, { type: s.type ?? '', value: s.value === null ? '' : String(s.value) }])),
                );
            })
            .catch(() => {
                if (!cancelled) setServices([]);
            });

        return () => {
            cancelled = true;
        };
    }, [open, user]);

    const rows = services ?? [];
    const multiBranch = new Set(rows.map((s) => s.branchName)).size > 1;
    // Task 188: bulk selection and apply are on the visible ones alone; saving sends all the
    // services.
    const term = search.trim().toLowerCase();
    const visible = term ? rows.filter((s) => s.serviceName.toLowerCase().includes(term)) : rows;
    const selectedRows = visible.filter((s) => selected.has(s.branchServiceId));
    const allSelected = visible.length > 0 && selectedRows.length === visible.length;

    function setTerm(id: number, patch: Partial<Term>) {
        setTerms((prev) => ({ ...prev, [id]: { ...prev[id], ...patch } }));
    }

    function toggleRow(id: number, checked: boolean) {
        setSelected((prev) => {
            const next = new Set(prev);
            if (checked) next.add(id);
            else next.delete(id);
            return next;
        });
    }

    // Fills the fields and does not save (Task 84). "Per measuring unit" skips a service sold by
    // the piece.
    function apply(targets: AgentServiceCommission[], term: Term) {
        const eligible = targets.filter((s) => term.type !== 'per_sqm' || s.measured);
        setTerms((prev) => ({ ...prev, ...Object.fromEntries(eligible.map((s) => [s.branchServiceId, term])) }));
    }

    function handleSave() {
        if (!user) return;

        transform(() => ({
            commissions: rows.map((s) => {
                const t = terms[s.branchServiceId];
                return {
                    branch_service_id: s.branchServiceId,
                    commission_type: t?.type ? t.type : null,
                    commission_value: t?.type ? Number(t.value || 0) : null,
                };
            }),
        }));

        put(agentCommissions.update(user.id).url, {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
        });
    }

    const firstError = Object.values(errors)[0] as string | undefined;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="flex max-h-[90vh] flex-col sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{user?.name ?? 'عمولات المندوب'}</DialogTitle>
                    <DialogDescription>
                        العمولة المحدَّدة هنا تُعبَّأ في نقطة البيع ولا يغيّرها الموظف. الخدمة بلا إعداد يكتب الموظف عمولتها يدوياً.
                    </DialogDescription>
                </DialogHeader>

                {services === null ? (
                    <p className="text-muted-foreground py-8 text-center text-sm">جاري التحميل...</p>
                ) : rows.length === 0 ? (
                    <p className="text-muted-foreground py-8 text-center text-sm">لا توجد خدمات نشطة في فروع هذا المندوب.</p>
                ) : (
                    <>
                        <div className="relative">
                            <Search className="text-muted-foreground pointer-events-none absolute end-3 top-1/2 size-4 -translate-y-1/2" />
                            <Input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="ابحث باسم الخدمة..." className="pe-9" />
                        </div>

                        <div className="bg-muted/60 flex flex-wrap items-center gap-2 rounded-lg px-3 py-2">
                            <div className="flex items-center gap-2">
                                <Checkbox
                                    id="agent-comm-select-all"
                                    checked={allSelected ? true : selectedRows.length > 0 ? 'indeterminate' : false}
                                    onCheckedChange={(c) => setSelected(c === true ? new Set(visible.map((s) => s.branchServiceId)) : new Set())}
                                />
                                <Label htmlFor="agent-comm-select-all" className="cursor-pointer text-xs whitespace-nowrap">
                                    {selectedRows.length > 0 ? `محدَّد ${selectedRows.length} من ${visible.length}` : 'تحديد الكل'}
                                </Label>
                            </div>
                            <AgentCommissionTypeSelect value={bulk.type} measured onChange={(type) => setBulk((b) => ({ ...b, type }))} />
                            <Input
                                type="number"
                                min="0"
                                step="0.01"
                                className="h-8 w-24 text-sm"
                                value={bulk.value}
                                disabled={!bulk.type}
                                onChange={(e) => setBulk((b) => ({ ...b, value: e.target.value }))}
                                placeholder="القيمة"
                                dir="ltr"
                                aria-label="قيمة العمولة للتطبيق الجماعي"
                            />
                            <Button type="button" size="sm" variant="secondary" onClick={() => apply(visible, bulk)}>
                                طبّق على الكل
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant="secondary"
                                disabled={selectedRows.length === 0}
                                onClick={() => apply(selectedRows, bulk)}
                            >
                                طبّق على المحدَّد
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant="ghost"
                                disabled={selectedRows.length === 0}
                                onClick={() => apply(selectedRows, { type: '', value: '' })}
                            >
                                تفريغ المحدَّد
                            </Button>
                        </div>

                        <div className="flex-1 space-y-2 overflow-y-auto py-2 pe-1">
                            {visible.length === 0 && <p className="text-muted-foreground py-6 text-center text-sm">لا خدمة مطابقة للبحث</p>}
                            {visible.map((s, i) => {
                                const t = terms[s.branchServiceId] ?? { type: '', value: '' };
                                return (
                                    <div key={s.branchServiceId}>
                                        {multiBranch && s.branchName !== visible[i - 1]?.branchName && (
                                            <p className="text-muted-foreground mt-3 mb-1 text-xs font-semibold">{s.branchName}</p>
                                        )}
                                        {s.isProduct && !(visible[i - 1]?.isProduct && visible[i - 1]?.branchName === s.branchName) && (
                                            <p className="text-muted-foreground mt-2 mb-1 text-xs">المنتجات</p>
                                        )}
                                        <div className="bg-muted/40 flex flex-wrap items-center justify-between gap-2 rounded-lg px-3 py-2">
                                            <div className="flex min-w-0 items-center gap-2">
                                                <Checkbox
                                                    id={`agent-comm-${s.branchServiceId}`}
                                                    checked={selected.has(s.branchServiceId)}
                                                    onCheckedChange={(c) => toggleRow(s.branchServiceId, c === true)}
                                                />
                                                <Label htmlFor={`agent-comm-${s.branchServiceId}`} className="truncate text-sm font-medium">
                                                    {s.serviceName}
                                                </Label>
                                            </div>
                                            <div className="flex items-center gap-1.5">
                                                <AgentCommissionTypeSelect
                                                    value={t.type}
                                                    measured={s.measured}
                                                    onChange={(type) => setTerm(s.branchServiceId, { type })}
                                                />
                                                <Input
                                                    type="number"
                                                    min="0"
                                                    max={t.type === 'percentage' ? 100 : undefined}
                                                    step="0.01"
                                                    className="h-8 w-24 text-sm"
                                                    value={t.value}
                                                    disabled={!t.type}
                                                    onChange={(e) => setTerm(s.branchServiceId, { value: e.target.value })}
                                                    placeholder="0"
                                                    dir="ltr"
                                                    aria-label={`عمولة ${s.serviceName}`}
                                                />
                                            </div>
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </>
                )}

                {firstError && <p className="text-destructive text-sm">{firstError}</p>}

                <DialogFooter>
                    <Button variant="outline" onClick={() => onOpenChange(false)} disabled={processing}>
                        إلغاء
                    </Button>
                    <Button onClick={handleSave} disabled={processing || rows.length === 0}>
                        {processing ? 'جاري الحفظ...' : 'حفظ'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
