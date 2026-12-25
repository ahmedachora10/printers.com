import { store, storeReason, update } from '@/actions/App/Http/Controllers/EmployeeDeductionController';
import { Button } from '@/components/ui/button';
import { Combobox } from '@/components/ui/combobox';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { type DeductionReasonOption, type EmployeeDeduction, type EmployeeOption } from '@/types/incentive';
import { useForm } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import InputError from '../input-error';

interface Props {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    employees: EmployeeOption[];
    reasons: DeductionReasonOption[];
    /** Task 126: the entry being edited, or null to record one. */
    editing?: EmployeeDeduction | null;
}

/**
 * Task 74: recording a deduction on an employee.
 *
 * Task 126: the same dialog edits it — value, reason and date. The deducted employee is locked when
 * editing: moving it to another person is a deletion and a new entry, not an edit.
 */
export default function DeductionFormModal({ open, onOpenChange, employees, reasons, editing = null }: Props) {
    const isEdit = editing !== null;
    const today = new Date().toISOString().slice(0, 10);

    // The fields are initialized once on mount — and the screen remounts the dialog with a `key`
    // for each entry it opens, so no manual reset is needed after each opening.
    const { data, setData, post, patch, processing, errors } = useForm({
        user_id: editing ? editing.userId.toString() : '',
        amount: editing ? editing.amount.toString() : '',
        deduction_reason_id: editing?.reason ?? '',
        reason_note: editing?.reasonNote ?? '',
        deducted_at: editing?.deductedAtDate ?? today,
        notes: editing?.notes ?? '',
    });

    // Task 253: a new reason is saved in the general list and selected at once.
    const [addingReason, setAddingReason] = useState(false);
    const reasonForm = useForm({ name: '' });

    function addReason() {
        reasonForm.post(storeReason.url(), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: (page) => {
                const name = reasonForm.data.name.trim();
                const added = (page.props.deductionReasons as DeductionReasonOption[] | undefined)?.find((r) => r.label === name);
                if (added) setData('deduction_reason_id', added.value);
                reasonForm.reset();
                setAddingReason(false);
            },
        });
    }

    function handleSubmit(e: React.FormEvent) {
        e.preventDefault();
        const done = { preserveScroll: true, onSuccess: () => onOpenChange(false) };

        if (editing) {
            patch(update.url(editing.id), done);
        } else {
            post(store.url(), done);
        }
    }

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{isEdit ? 'تعديل حسم' : 'تسجيل حسم على موظف'}</DialogTitle>
                </DialogHeader>

                <form id="deduction-form" onSubmit={handleSubmit} className="space-y-4 py-2">
                    <div className="space-y-1">
                        <Label htmlFor="deduction-employee">الموظف</Label>
                        <Select value={data.user_id} onValueChange={(val) => setData('user_id', val)} disabled={isEdit}>
                            <SelectTrigger id="deduction-employee">
                                <SelectValue placeholder="اختر الموظف" />
                            </SelectTrigger>
                            <SelectContent>
                                {employees.map((emp) => (
                                    <SelectItem key={emp.id} value={emp.id.toString()}>
                                        {emp.name}
                                        {emp.branchName ? ` — ${emp.branchName}` : ''}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <InputError message={errors.user_id} />
                        {isEdit && (
                            <p className="text-muted-foreground text-xs">
                                الموظف لا يُغيَّر — نقل الحسم إلى غيره يكون بحذف هذا القيد وتسجيل قيدٍ جديد.
                            </p>
                        )}
                    </div>

                    <div className="space-y-1">
                        <Label htmlFor="deduction-amount">قيمة الحسم (ر.س)</Label>
                        <Input
                            id="deduction-amount"
                            type="number"
                            min="0"
                            step="0.01"
                            value={data.amount}
                            onChange={(e) => setData('amount', e.target.value)}
                            placeholder="0.00"
                            dir="ltr"
                        />
                        <InputError message={errors.amount} />
                    </div>

                    <div className="space-y-1">
                        <Label htmlFor="deduction-reason">سبب الحسم</Label>
                        <div className="flex items-start gap-2">
                            <div className="min-w-0 flex-1">
                                <Combobox
                                    id="deduction-reason"
                                    inline
                                    options={reasons}
                                    value={data.deduction_reason_id}
                                    onChange={(val) => setData('deduction_reason_id', val)}
                                    placeholder="اختر السبب"
                                    searchPlaceholder="ابحث في الأسباب..."
                                    triggerClassName="w-full"
                                />
                            </div>
                            {!addingReason && (
                                <Button type="button" variant="outline" onClick={() => setAddingReason(true)}>
                                    <Plus className="size-4" /> سبب جديد
                                </Button>
                            )}
                        </div>
                        <InputError message={errors.deduction_reason_id} />
                        {addingReason && (
                            <div className="flex gap-2 pt-1">
                                <Input
                                    aria-label="السبب الجديد"
                                    autoFocus
                                    value={reasonForm.data.name}
                                    onChange={(e) => reasonForm.setData('name', e.target.value)}
                                    onKeyDown={(e) => {
                                        // Enter here saves the reason, not the whole deduction.
                                        if (e.key === 'Enter') {
                                            e.preventDefault();
                                            addReason();
                                        }
                                    }}
                                    placeholder="اكتب السبب الجديد"
                                />
                                <Button type="button" onClick={addReason} disabled={reasonForm.processing || !reasonForm.data.name.trim()}>
                                    حفظ
                                </Button>
                                <Button type="button" variant="ghost" onClick={() => setAddingReason(false)}>
                                    إلغاء
                                </Button>
                            </div>
                        )}
                        <InputError message={reasonForm.errors.name} />
                    </div>

                    {/* Task 253: the explanation is required with every reason. */}
                    <div className="space-y-1">
                        <Label htmlFor="deduction-reason-note">شرح السبب</Label>
                        <Input
                            id="deduction-reason-note"
                            value={data.reason_note}
                            onChange={(e) => setData('reason_note', e.target.value)}
                            placeholder="اكتب الحالة التي استوجبت الحسم"
                        />
                        <InputError message={errors.reason_note} />
                    </div>

                    {isEdit && (
                        <div className="space-y-1">
                            <Label htmlFor="deduction-date">التاريخ</Label>
                            <Input
                                id="deduction-date"
                                type="date"
                                value={data.deducted_at}
                                onChange={(e) => setData('deducted_at', e.target.value)}
                                dir="ltr"
                            />
                            <InputError message={errors.deducted_at} />
                        </div>
                    )}

                    <div className="space-y-1">
                        <Label htmlFor="deduction-notes">ملاحظات</Label>
                        <textarea
                            id="deduction-notes"
                            rows={2}
                            value={data.notes}
                            onChange={(e: React.ChangeEvent<HTMLTextAreaElement>) => setData('notes', e.target.value)}
                            placeholder="اختياري"
                            className="border-input bg-background ring-offset-background placeholder:text-muted-foreground focus-visible:ring-ring flex min-h-[64px] w-full rounded-md border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50"
                        />
                        <InputError message={errors.notes} />
                    </div>

                    <p className="text-muted-foreground text-xs">
                        الحسم لا يمسّ عمولة الموظف ولا مكافأته: يُعرض بجانبهما في كشفه. وكلُّ تعديلٍ عليه مكتوبٌ في سجلّه.
                    </p>

                    {/* Task 126: the edit log — old ⇒ new, by whom and when. */}
                    {editing && editing.history.length > 0 && (
                        <div className="space-y-2 border-t pt-3">
                            <p className="text-sm font-semibold">سجلّ التعديلات</p>
                            {editing.history.map((entry) => (
                                <div key={entry.id} className="text-muted-foreground text-xs">
                                    <p className="font-medium">
                                        {entry.byName ?? '—'} — {entry.at}
                                    </p>
                                    {entry.changes.map((change) => (
                                        <p key={change.label}>
                                            {change.label}: {change.old} ⇐ {change.new}
                                        </p>
                                    ))}
                                </div>
                            ))}
                        </div>
                    )}
                </form>

                <DialogFooter>
                    <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={processing}>
                        إلغاء
                    </Button>
                    <Button type="submit" form="deduction-form" disabled={processing}>
                        {processing ? 'جاري الحفظ...' : isEdit ? 'حفظ التعديلات' : 'تسجيل الحسم'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
