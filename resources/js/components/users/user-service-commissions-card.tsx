import CommissionRateInput, { rateFrom, ratePayload, type RateValue } from '@/components/commission-rate-input';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import serviceCommissions from '@/routes/users/service-commissions';
import { type UserServiceCommission } from '@/types/user';
import { useForm } from '@inertiajs/react';
import { Percent, Search } from 'lucide-react';
import { useState } from 'react';

interface Props {
    userId: number;
    canEdit: boolean;
    services: UserServiceCommission[];
    onSaved?: () => void;
}

// Local rate input keyed by branch service. An empty value means "no rate" — the
// employee earns 0% commission for that service until a rate is set.
type RateMap = Record<number, RateValue>;

const EMPTY: RateValue = { value: '', fixed: false };

function initialRates(services: UserServiceCommission[]): RateMap {
    return Object.fromEntries(services.map((s) => [s.branchServiceId, rateFrom(s.commissionPct, s.commissionAmount)]));
}

export default function UserServiceCommissionsCard({ userId, canEdit, services, onSaved }: Props) {
    const [rates, setRates] = useState<RateMap>(() => initialRates(services));
    // Task 84: bulk selection — pure view state that is never sent to the server.
    const [selected, setSelected] = useState<Set<number>>(() => new Set());
    const [bulkRate, setBulkRate] = useState<RateValue>(EMPTY);
    const [search, setSearch] = useState('');
    const { transform, put, processing } = useForm({});

    // Task 188: bulk selection and apply are on the visible ones alone — otherwise it would apply
    // to what the user does not see. Saving still sends all the services, so nothing outside the
    // search is lost.
    const term = search.trim().toLowerCase();
    const visible = term ? services.filter((s) => s.serviceName.toLowerCase().includes(term)) : services;
    const selectedIds = visible.map((s) => s.branchServiceId).filter((id) => selected.has(id));
    const allSelected = visible.length > 0 && selectedIds.length === visible.length;
    const someSelected = selectedIds.length > 0 && !allSelected;

    function toggleRow(branchServiceId: number, checked: boolean) {
        setSelected((prev) => {
            const next = new Set(prev);
            if (checked) next.add(branchServiceId);
            else next.delete(branchServiceId);
            return next;
        });
    }

    function toggleAll(checked: boolean) {
        setSelected(checked ? new Set(visible.map((s) => s.branchServiceId)) : new Set());
    }

    /**
     * Fills the fields and does not save: saving stays with the save commissions button, so the
     * user sees what will be saved and excludes what they like before sending — an apply that saves
     * directly would make one mistake touch thirteen services at once.
     */
    function applyRate(ids: number[], rate: RateValue) {
        if (ids.length === 0) return;

        setRates((prev) => ({ ...prev, ...Object.fromEntries(ids.map((id) => [id, { ...rate, value: rate.value.trim() }])) }));
    }

    function handleSave() {
        transform(() => ({
            // Empty means null, i.e. "no row", i.e. 0% (the M15 rule), and is not turned into a
            // numeric zero: the difference between them is what tells "not set" from "set to zero".
            commissions: services.map((s) => ({ branch_service_id: s.branchServiceId, ...ratePayload(rates[s.branchServiceId]) })),
        }));

        put(serviceCommissions.update(userId).url, {
            preserveScroll: true,
            onSuccess: () => onSaved?.(),
        });
    }

    return (
        <Card>
            <CardHeader>
                <CardTitle className="flex items-center gap-2">
                    <Percent className="size-5" />
                    عمولات الخدمات
                </CardTitle>
            </CardHeader>
            <CardContent>
                {services.length === 0 ? (
                    <p className="text-muted-foreground py-6 text-center text-sm">لا توجد خدمات نشطة في هذا الفرع</p>
                ) : (
                    <>
                        <p className="text-muted-foreground mb-3 text-xs">
                            نسبة هذا الموظف أو مبلغٌ ثابت لكل وحدة (اضغط % للتبديل). الخدمة بدون قيمة تعني عمولة 0%.
                        </p>

                        <div className="relative mb-3">
                            <Search className="text-muted-foreground pointer-events-none absolute end-3 top-1/2 size-4 -translate-y-1/2" />
                            <Input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="ابحث باسم الخدمة..." className="pe-9" />
                        </div>

                        {canEdit && (
                            <div className="bg-muted/60 mb-3 flex flex-wrap items-center gap-2 rounded-lg px-3 py-2">
                                <div className="flex items-center gap-2">
                                    <Checkbox
                                        id="svc-comm-select-all"
                                        checked={allSelected ? true : someSelected ? 'indeterminate' : false}
                                        onCheckedChange={(checked) => toggleAll(checked === true)}
                                        className="data-[state=indeterminate]:bg-primary/50 data-[state=indeterminate]:text-primary-foreground"
                                    />
                                    <Label htmlFor="svc-comm-select-all" className="cursor-pointer text-xs whitespace-nowrap">
                                        {selectedIds.length > 0 ? `محدَّد ${selectedIds.length} من ${visible.length}` : 'تحديد الكل'}
                                    </Label>
                                </div>

                                <CommissionRateInput rate={bulkRate} onChange={setBulkRate} label="العمولة للتطبيق الجماعي" />

                                <div className="flex flex-wrap items-center gap-1.5">
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="secondary"
                                        onClick={() =>
                                            applyRate(
                                                visible.map((s) => s.branchServiceId),
                                                bulkRate,
                                            )
                                        }
                                    >
                                        طبّق على الكل
                                    </Button>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="secondary"
                                        disabled={selectedIds.length === 0}
                                        onClick={() => applyRate(selectedIds, bulkRate)}
                                    >
                                        طبّق على المحدَّد
                                    </Button>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="ghost"
                                        disabled={selectedIds.length === 0}
                                        onClick={() => applyRate(selectedIds, EMPTY)}
                                    >
                                        تفريغ المحدَّد
                                    </Button>
                                </div>
                            </div>
                        )}

                        <div className="space-y-2">
                            {visible.length === 0 && <p className="text-muted-foreground py-6 text-center text-sm">لا خدمة مطابقة للبحث</p>}
                            {[...visible]
                                .sort((a, b) => Number(a.isProduct) - Number(b.isProduct))
                                .map((s, i, rows) => (
                                    <div key={s.branchServiceId}>
                                        {/* Client answers (question 5): products in a section of their own after services. */}
                                        {s.isProduct && !rows[i - 1]?.isProduct && (
                                            <p className="text-muted-foreground pt-2 pb-1 text-xs font-semibold">المنتجات</p>
                                        )}
                                        <div className="bg-muted/40 flex items-center justify-between gap-3 rounded-lg px-3 py-2">
                                            <div className="flex min-w-0 items-center gap-2">
                                                {canEdit && (
                                                    <Checkbox
                                                        id={`svc-comm-${s.branchServiceId}`}
                                                        checked={selected.has(s.branchServiceId)}
                                                        onCheckedChange={(checked) => toggleRow(s.branchServiceId, checked === true)}
                                                        aria-label={`تحديد ${s.serviceName}`}
                                                    />
                                                )}
                                                <Label
                                                    htmlFor={canEdit ? `svc-comm-${s.branchServiceId}` : undefined}
                                                    className="truncate text-sm font-medium"
                                                >
                                                    {s.serviceName}
                                                </Label>
                                            </div>
                                            <CommissionRateInput
                                                rate={rates[s.branchServiceId] ?? EMPTY}
                                                onChange={(next) => setRates((prev) => ({ ...prev, [s.branchServiceId]: next }))}
                                                disabled={!canEdit}
                                                label={`عمولة ${s.serviceName}`}
                                            />
                                        </div>
                                    </div>
                                ))}
                        </div>

                        {canEdit && (
                            <div className="mt-4 flex justify-end">
                                <Button size="sm" onClick={handleSave} disabled={processing}>
                                    {processing ? 'جاري الحفظ...' : 'حفظ العمولات'}
                                </Button>
                            </div>
                        )}
                    </>
                )}
            </CardContent>
        </Card>
    );
}
