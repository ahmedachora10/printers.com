import { store, update } from '@/actions/App/Http/Controllers/UserController';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { PasswordInput } from '@/components/ui/password-input';
import { RichTextField } from '@/components/ui/rich-text-field';
import UserAttachmentsSection from '@/components/users/user-attachments-section';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { todayIso } from '@/lib/utils';
import { type BranchOption, type ManagedUser, type RoleOption } from '@/types/user';
import { useForm } from '@inertiajs/react';
import InputError from '../input-error';
import { useEffect } from 'react';

interface Props {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    user?: ManagedUser;
    roles: RoleOption[];
    branches: BranchOption[];
    isSuperAdmin: boolean;
}

export default function UserFormModal({ open, onOpenChange, user, roles, branches, isSuperAdmin }: Props) {
    const isEdit = !!user;

    const { data, setData, post, put, processing, errors, reset } = useForm({
        name:                     user?.name ?? '',
        username:                 user?.username ?? '',
        email:                    user?.email ?? '',
        phone:                    user?.phone ?? '',
        password:                 '',
        password_confirmation:    '',
        role:                     user?.role ?? '',
        branch_id:                user?.branchId?.toString() ?? '',
        salary:                   user?.salary?.toString() ?? '0',
        salary_from:              todayIso().slice(0, 7),
        base_commission_pct:      user?.baseCommissionPct?.toString() ?? '0',
        referral_commission_pct:  user?.referralCommissionPct?.toString() ?? '0',
        joined_date:              user?.joinedDate ?? '',
        notes:                    user?.notes ?? '',
        is_active:                user?.isActive ?? true,
        is_agent:                 user?.isAgent ?? false,
        permissions:              user?.permissions ?? [],
    });
    const grantable = roles.find((r) => r.value === data.role)?.permissions;

    useEffect(() => {
        if (user) {
            setData({
                name: user.name ?? '',
                username: user.username ?? '',
                email: user.email ?? '',
                phone: user.phone ?? '',
                password: '',
                password_confirmation: '',
                role: user.role ?? '',
                branch_id: user.branchId?.toString() ?? '',
                salary: user.salary?.toString() ?? '0',
                salary_from: todayIso().slice(0, 7),
                base_commission_pct: user.baseCommissionPct?.toString() ?? '0',
                referral_commission_pct: user.referralCommissionPct?.toString() ?? '0',
                joined_date: user.joinedDate ?? '',
                notes: user.notes ?? '',
                is_active: user.isActive ?? true,
                is_agent: user.isAgent ?? false,
                permissions: user.permissions ?? [],
            });
        } else {
            reset();
        }
    }, [user, open]);

    function handleSubmit(e: React.FormEvent) {
        e.preventDefault();

        if (isEdit) {
            put(update.url(user), {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => { onOpenChange(false); reset(); },
            });
        } else {
            post(store.url(), {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => { onOpenChange(false); reset(); },
            });
        }
    }

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>{isEdit ? 'تعديل مستخدم' : 'إضافة مستخدم'}</DialogTitle>
                </DialogHeader>

                <form id="user-form" onSubmit={handleSubmit} className="space-y-4 py-2">
                    <div className="grid grid-cols-2 gap-4">
                        <div className="space-y-1">
                            <Label htmlFor="user-name">الاسم</Label>
                            <Input
                                id="user-name"
                                value={data.name}
                                onChange={(e) => setData('name', e.target.value)}
                                placeholder="الاسم الكامل"
                                autoFocus
                            />
                            <InputError message={errors.name} />
                        </div>

                        <div className="space-y-1">
                            <Label htmlFor="user-username">اسم المستخدم</Label>
                            <Input
                                id="user-username"
                                value={data.username}
                                onChange={(e) => setData('username', e.target.value)}
                                placeholder="username"
                                dir="ltr"
                            />
                            <InputError message={errors.username} />
                        </div>
                    </div>

                    <div className="grid grid-cols-2 gap-4">
                        <div className="space-y-1">
                            <Label htmlFor="user-email">البريد الإلكتروني</Label>
                            <Input
                                id="user-email"
                                type="email"
                                value={data.email}
                                onChange={(e) => setData('email', e.target.value)}
                                placeholder="email@example.com"
                                dir="ltr"
                            />
                            <InputError message={errors.email} />
                        </div>

                        <div className="space-y-1">
                            <Label htmlFor="user-phone">رقم الجوال</Label>
                            <Input
                                id="user-phone"
                                value={data.phone}
                                onChange={(e) => setData('phone', e.target.value)}
                                placeholder="05xxxxxxxx"
                                dir="ltr"
                            />
                            <InputError message={errors.phone} />
                        </div>
                    </div>

                    <div className="grid grid-cols-2 gap-4">
                        <div className="space-y-1">
                            <Label htmlFor="user-password">
                                كلمة المرور {isEdit && <span className="text-xs text-muted-foreground">(اتركها فارغة لعدم التغيير)</span>}
                            </Label>
                            <PasswordInput
                                id="user-password"
                                value={data.password}
                                onChange={(e) => setData('password', e.target.value)}
                                placeholder="••••••••"
                                dir="ltr"
                                autoComplete="new-password"
                                withGenerator
                                onGenerate={(password) => {
                                    setData('password', password);
                                    setData('password_confirmation', password);
                                }}
                            />
                            <InputError message={errors.password} />
                        </div>

                        <div className="space-y-1">
                            <Label htmlFor="user-password-confirm">تأكيد كلمة المرور</Label>
                            <PasswordInput
                                id="user-password-confirm"
                                value={data.password_confirmation}
                                onChange={(e) => setData('password_confirmation', e.target.value)}
                                placeholder="••••••••"
                                dir="ltr"
                                autoComplete="new-password"
                            />
                        </div>
                    </div>

                    <div className="grid grid-cols-2 gap-4">
                        <div className="space-y-1">
                            <Label htmlFor="user-role">الدور</Label>
                            <Select
                                value={data.role}
                                onValueChange={(val) => setData('role', val)}
                            >
                                <SelectTrigger id="user-role">
                                    <SelectValue placeholder="اختر الدور" />
                                </SelectTrigger>
                                <SelectContent>
                                    {roles.map((r) => (
                                        <SelectItem key={r.value} value={r.value}>
                                            {r.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={errors.role} />
                        </div>

                        {isSuperAdmin && (
                            <div className="space-y-1">
                                <Label htmlFor="user-branch">الفرع</Label>
                                <Select
                                    value={data.branch_id || 'none'}
                                    onValueChange={(val) => setData('branch_id', val === 'none' ? '' : val)}
                                >
                                    <SelectTrigger id="user-branch">
                                        <SelectValue placeholder="اختر الفرع" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="none">بدون فرع</SelectItem>
                                        {branches.map((b) => (
                                            <SelectItem key={b.id} value={b.id.toString()}>
                                                {b.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <InputError message={errors.branch_id} />
                            </div>
                        )}
                    </div>

                    {/* Task 312: the products screen comes with the role; the rest is the super admin's to grant. */}
                    {data.role === 'products-manager' && !isSuperAdmin && (
                        <p className="text-muted-foreground text-xs">يدير منتجات الفرع، وبقية صلاحياته يحدّدها مدير النظام.</p>
                    )}
                    {grantable && (
                        <fieldset className="space-y-2 rounded-lg border p-3">
                            <legend className="px-1 text-sm font-medium">صلاحيات مسؤول المنتجات</legend>
                            <p className="text-muted-foreground text-xs">يضيف منتجات فرعه ويعدّلها دائماً، وتُمنح له إضافةً:</p>
                            <div className="grid gap-2 sm:grid-cols-2">
                                {grantable.map((p) => (
                                    <Label key={p.value} className="flex cursor-pointer items-center gap-2 font-normal">
                                        <Checkbox
                                            checked={data.permissions.includes(p.value)}
                                            onCheckedChange={(on) =>
                                                setData(
                                                    'permissions',
                                                    on === true ? [...data.permissions, p.value] : data.permissions.filter((v) => v !== p.value),
                                                )
                                            }
                                        />
                                        {p.label}
                                    </Label>
                                ))}
                            </div>
                            <InputError message={errors.permissions} />
                        </fieldset>
                    )}

                    <div className="grid grid-cols-3 gap-4">
                        <div className="space-y-1">
                            <Label htmlFor="user-salary">الراتب (ر.س)</Label>
                            <Input
                                id="user-salary"
                                type="number"
                                min="0"
                                step="0.01"
                                value={data.salary}
                                onChange={(e) => setData('salary', e.target.value)}
                                dir="ltr"
                            />
                            <InputError message={errors.salary} />
                            {/* Task 257: a new salary effective from a month — this month or later, and the past keeps its salary. */}
                            {isEdit && Number(data.salary) !== user.salary && (
                                <div className="space-y-1 pt-1">
                                    <Label htmlFor="user-salary-from" className="text-muted-foreground text-xs">
                                        يسري من شهر
                                    </Label>
                                    <Input
                                        id="user-salary-from"
                                        type="month"
                                        min={todayIso().slice(0, 7)}
                                        value={data.salary_from}
                                        onChange={(e) => e.target.value && setData('salary_from', e.target.value)}
                                        dir="ltr"
                                    />
                                    <InputError message={errors.salary_from} />
                                </div>
                            )}
                        </div>

                        <div className="space-y-1">
                            <Label htmlFor="user-base-comm">العمولة الأساسية %</Label>
                            <Input
                                id="user-base-comm"
                                type="number"
                                min="0"
                                max="100"
                                step="0.01"
                                value={data.base_commission_pct}
                                onChange={(e) => setData('base_commission_pct', e.target.value)}
                                dir="ltr"
                            />
                            <p className="text-muted-foreground text-[11px] leading-tight">
                                تُسجَّل تلقائياً كنسبة هذا الموظف على أي خدمة تُضاف لفرعه لاحقاً، ويمكن تعديلها لكل خدمة على حدة.
                            </p>
                            <InputError message={errors.base_commission_pct} />
                        </div>

                        <div className="space-y-1">
                            <Label htmlFor="user-ref-comm">عمولة الإحالة %</Label>
                            <Input
                                id="user-ref-comm"
                                type="number"
                                min="0"
                                max="100"
                                step="0.01"
                                value={data.referral_commission_pct}
                                onChange={(e) => setData('referral_commission_pct', e.target.value)}
                                dir="ltr"
                            />
                            <InputError message={errors.referral_commission_pct} />
                        </div>
                    </div>

                    <div className="space-y-1">
                        <Label htmlFor="user-joined">تاريخ الالتحاق</Label>
                        <Input
                            id="user-joined"
                            type="date"
                            value={data.joined_date}
                            onChange={(e) => setData('joined_date', e.target.value)}
                            dir="ltr"
                        />
                        <InputError message={errors.joined_date} />
                    </div>

                    <div className="space-y-1">
                        <Label htmlFor="user-notes">ملاحظات</Label>
                        <RichTextField
                            id="user-notes"
                            value={data.notes}
                            onChange={(html) => setData('notes', html)}
                            placeholder="ملاحظات إدارية عن المستخدم..."
                            disabled={processing}
                        />
                        <InputError message={errors.notes} />
                    </div>

                    {/* Attachments are uploaded through their own route as soon as they are chosen,
                        so they are shown only for a saved user — there is no id before saving
                        anyway. */}
                    {isEdit && user && <UserAttachmentsSection userId={user.id} canManage />}

                    {/* A second role on top of the main one: it appears in the agent lists, and its terms are set from the agents page. */}
                    {data.role && data.role !== 'agent' && (
                        <div className="flex items-center gap-2">
                            <Checkbox
                                id="user-is-agent"
                                checked={data.is_agent}
                                onCheckedChange={(checked) => setData('is_agent', checked === true)}
                            />
                            <Label htmlFor="user-is-agent" className="cursor-pointer">
                                مندوب أيضاً
                            </Label>
                            <span className="text-xs text-muted-foreground">— تُضبط شروط الخصم والفروع من صفحة المناديب</span>
                            <InputError message={errors.is_agent} />
                        </div>
                    )}

                    <div className="flex items-center gap-2">
                        <Checkbox
                            id="user-is-active"
                            checked={data.is_active}
                            onCheckedChange={(checked) => setData('is_active', checked === true)}
                        />
                        <Label htmlFor="user-is-active" className="cursor-pointer">
                            نشط
                        </Label>
                    </div>
                </form>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => onOpenChange(false)}
                        disabled={processing}
                    >
                        إلغاء
                    </Button>
                    <Button type="submit" form="user-form" disabled={processing}>
                        {processing ? 'جاري الحفظ...' : isEdit ? 'حفظ التعديلات' : 'إضافة'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
