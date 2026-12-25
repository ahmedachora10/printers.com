import { updateGeneral, updateInventoryAlerts, updatePaymentMethods } from '@/actions/App/Http/Controllers/AppSettingController';
import { destroy, toggleStatus } from '@/actions/App/Http/Controllers/PaymentMethodController';
import BankAccountsTab, { type BankAccount } from '@/components/app-settings/bank-accounts-tab';
import BranchProfileTab from '@/components/app-settings/branch-profile-tab';
import LoyaltyTab from '@/components/app-settings/loyalty-tab';
import NetworkDevicesTab, { type CardType, type NetworkDevice } from '@/components/app-settings/network-devices-tab';
import PaymentMethodFormModal from '@/components/app-settings/payment-method-form-modal';
import { scopeLabel } from '@/components/branch-scope-field';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { type Branch } from '@/types/branch';
import { type City } from '@/types/city';
import { type AppSettingsGeneralData, type AppSettingsInventoryData, type AppSettingsLoyaltyData, type PaymentMethod } from '@/types/payment-method';
import { router, useForm } from '@inertiajs/react';
import { Banknote, CreditCard, Paperclip, Pencil, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';

const VALID_TABS = ['general', 'branch-profile', 'payment-methods', 'network-devices', 'bank-accounts', 'loyalty', 'inventory-alerts'] as const;
type TabValue = (typeof VALID_TABS)[number];

function getInitialTab(isSuperAdmin: boolean, hasBranchProfile: boolean): TabValue {
    // `general` holds global-only settings and `branch-profile` needs an owned
    // branch, so neither is a safe landing tab for every role.
    const fallback: TabValue = isSuperAdmin ? 'general' : hasBranchProfile ? 'branch-profile' : 'payment-methods';

    if (typeof window !== 'undefined') {
        const param = new URLSearchParams(window.location.search).get('tab') as TabValue;
        if (param === 'general' && !isSuperAdmin) return fallback;
        if (param === 'branch-profile' && !hasBranchProfile) return fallback;
        if (VALID_TABS.includes(param)) return param;
    }

    return fallback;
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'الإعدادات', href: '/app-settings' }];

interface Props {
    generalSettings: AppSettingsGeneralData;
    /** Non-null only for the manager of that branch — super-admins use /branches. */
    branchProfile: Branch | null;
    cities: City[];
    inventoryAlerts: AppSettingsInventoryData;
    paymentMethods: PaymentMethod[];
    enabledPaymentMethodIds: number[];
    /** Task 59: the branch manager adds and deletes their branch's methods, not the general ones. */
    canManagePaymentMethods: boolean;
    /** Task 146 */
    networkDevices: NetworkDevice[];
    cardTypes: CardType[];
    canCreateCardTypes: boolean;
    canManageNetworkDevices: boolean;
    /** Task 187 */
    bankAccounts: BankAccount[];
    canManageBankAccounts: boolean;
    isSuperAdmin: boolean;
    loyaltyConfig: AppSettingsLoyaltyData | null;
    canConfigureLoyalty: boolean;
    /**
     * Task 52: for the super admin alone — everyone else configures their own branch, so they have
     * no picker.
     */
    loyaltyBranches: { id: number; name: string }[];
    /** The branch `loyaltyConfig` belongs to. */
    loyaltyBranchId: number | null;
}

export default function AppSettingsIndex({
    generalSettings,
    branchProfile,
    cities,
    inventoryAlerts,
    paymentMethods,
    enabledPaymentMethodIds,
    canManagePaymentMethods,
    networkDevices,
    cardTypes,
    canCreateCardTypes,
    canManageNetworkDevices,
    bankAccounts,
    canManageBankAccounts,
    isSuperAdmin,
    loyaltyConfig,
    canConfigureLoyalty,
    loyaltyBranches,
    loyaltyBranchId,
}: Props) {
    const [activeTab, setActiveTab] = useState<TabValue>(() => getInitialTab(isSuperAdmin, !!branchProfile));
    const [pmFormOpen, setPmFormOpen] = useState(false);
    const [editing, setEditing] = useState<PaymentMethod | null>(null);
    const [deleting, setDeleting] = useState<PaymentMethod | null>(null);

    const defaultEnabledIds =
        enabledPaymentMethodIds.length > 0 ? enabledPaymentMethodIds : paymentMethods.filter((pm) => pm.isActive).map((pm) => pm.id);

    const [branchEnabledIds, setBranchEnabledIds] = useState<number[]>(defaultEnabledIds);

    const generalForm = useForm({
        app_name: generalSettings.appName ?? '',
        default_vat_pct: generalSettings.defaultVatPct ?? '15.00',
    });

    const inventoryForm = useForm({
        min_stock_alert_threshold: inventoryAlerts.minStockAlertThreshold ?? '10',
        stock_warning_pct: inventoryAlerts.stockWarningPct ?? '50',
    });

    function openCreate() {
        setEditing(null);
        setPmFormOpen(true);
    }

    function openEdit(pm: PaymentMethod) {
        setEditing(pm);
        setPmFormOpen(true);
    }

    function handleAdminToggle(pm: PaymentMethod) {
        router.patch(toggleStatus.url(pm), {}, { preserveScroll: true });
    }

    function handleDelete() {
        if (!deleting) return;
        router.delete(destroy.url(deleting), {
            preserveScroll: true,
            onFinish: () => setDeleting(null),
        });
    }

    function handleBranchToggle(pmId: number, enabled: boolean) {
        const next = enabled ? [...branchEnabledIds, pmId] : branchEnabledIds.filter((id) => id !== pmId);
        setBranchEnabledIds(next);
        router.put(updatePaymentMethods.url(), { enabled_ids: next }, { preserveScroll: true });
    }

    function submitGeneral(e: React.FormEvent) {
        e.preventDefault();
        generalForm.put(updateGeneral.url(), { preserveScroll: true });
    }

    function handleTabChange(value: string) {
        setActiveTab(value as TabValue);
        const url = new URL(window.location.href);
        url.searchParams.set('tab', value);
        window.history.replaceState({}, '', url.toString());
    }

    function submitInventory(e: React.FormEvent) {
        e.preventDefault();
        inventoryForm.put(updateInventoryAlerts.url(), { preserveScroll: true });
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="p-6">
                <div className="mb-6">
                    <h1 className="text-2xl font-bold">الإعدادات</h1>
                </div>

                <Tabs value={activeTab} onValueChange={handleTabChange}>
                    <TabsList className="mb-6 w-full justify-start">
                        {isSuperAdmin && <TabsTrigger value="general">عام</TabsTrigger>}
                        {branchProfile && <TabsTrigger value="branch-profile">بيانات الفرع</TabsTrigger>}
                        <TabsTrigger value="payment-methods">طرق الدفع</TabsTrigger>
                        <TabsTrigger value="network-devices">أجهزة الشبكة</TabsTrigger>
                        <TabsTrigger value="bank-accounts">الحسابات البنكية</TabsTrigger>
                        <TabsTrigger value="loyalty">برنامج الولاء</TabsTrigger>
                        <TabsTrigger value="inventory-alerts">تنبيهات المخزون</TabsTrigger>
                    </TabsList>

                    {/* ── General (global settings, super-admin only) ──── */}
                    {isSuperAdmin && (
                        <TabsContent value="general">
                            <div className="rounded-lg border p-6">
                                <h2 className="mb-4 text-lg font-semibold">الإعدادات العامة</h2>
                                <form onSubmit={submitGeneral} className="space-y-4">
                                    <div className="space-y-1">
                                        <Label htmlFor="app-name">اسم التطبيق</Label>
                                        <Input
                                            id="app-name"
                                            value={generalForm.data.app_name}
                                            onChange={(e) => generalForm.setData('app_name', e.target.value)}
                                        />
                                        <InputError message={generalForm.errors.app_name} />
                                    </div>

                                    <div className="space-y-1">
                                        <Label htmlFor="default-vat">نسبة ضريبة القيمة المضافة الافتراضية (%)</Label>
                                        <Input
                                            id="default-vat"
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            max="100"
                                            value={generalForm.data.default_vat_pct}
                                            onChange={(e) => generalForm.setData('default_vat_pct', e.target.value)}
                                        />
                                        <p className="text-muted-foreground text-xs">التغييرات لا تُطبَّق بأثر رجعي على الفواتير السابقة.</p>
                                        <InputError message={generalForm.errors.default_vat_pct} />
                                    </div>

                                    <Button type="submit" disabled={generalForm.processing}>
                                        {generalForm.processing ? 'جاري الحفظ...' : 'حفظ الإعدادات'}
                                    </Button>
                                </form>
                            </div>
                        </TabsContent>
                    )}

                    {/* ── Branch data (the branch's own manager) ───────── */}
                    {branchProfile && (
                        <TabsContent value="branch-profile">
                            <BranchProfileTab branch={branchProfile} cities={cities} />
                        </TabsContent>
                    )}

                    {/* ── Payment Methods ──────────────────────────────── */}
                    <TabsContent value="payment-methods">
                        {/* Task 59: a single list for both roles. A general row belongs to the super
                            admin, and a branch row to its manager — and `canEdit` from the server is
                            what decides whether the edit buttons show, not the role in the UI. */}
                        <div className="rounded-lg border">
                            <div className="flex flex-wrap items-center justify-between gap-3 border-b p-4">
                                <div>
                                    <h2 className="text-lg font-semibold">طرق الدفع</h2>
                                    <p className="text-muted-foreground text-sm">
                                        {isSuperAdmin
                                            ? 'حدّد لكل طريقة فرعاً أو عدّة فروع، أو اتركها عامة لكل الفروع.'
                                            : 'الطرق العامة متاحة لكل الفروع، وما تضيفه هنا يخصّ فرعك وحده. المفتاح يتحكم بظهورها عند إنشاء الفواتير.'}
                                    </p>
                                </div>
                                {canManagePaymentMethods && (
                                    <Button size="sm" onClick={openCreate}>
                                        <Plus className="size-4" /> إضافة طريقة دفع
                                    </Button>
                                )}
                            </div>

                            {paymentMethods.length === 0 ? (
                                <p className="text-muted-foreground p-6 text-center text-sm">لا توجد طرق دفع متاحة.</p>
                            ) : (
                                <ul className="divide-y">
                                    {paymentMethods.map((pm) => (
                                        <li key={pm.id} className="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                                            <div className="flex min-w-0 flex-wrap items-center gap-2">
                                                <CreditCard className="text-muted-foreground size-4 shrink-0" />
                                                <span className="font-medium">{pm.name}</span>
                                                {/* The scope: a general method every branch inherits, or one branch or several (Task 242). */}
                                                <Badge variant="outline" className="text-muted-foreground">
                                                    {scopeLabel(pm)}
                                                </Badge>
                                                {isSuperAdmin && (
                                                    <button onClick={() => handleAdminToggle(pm)} className="cursor-pointer">
                                                        {pm.isActive ? (
                                                            <Badge variant="outline" className="gap-1.5 border-green-200 bg-green-50 text-green-700">
                                                                <span className="inline-block size-1.5 rounded-full bg-green-500" />
                                                                نشطة
                                                            </Badge>
                                                        ) : (
                                                            <Badge
                                                                variant="outline"
                                                                className="border-border bg-muted/60 text-muted-foreground gap-1.5"
                                                            >
                                                                <span className="bg-muted-foreground/50 inline-block size-1.5 rounded-full" />
                                                                غير نشطة
                                                            </Badge>
                                                        )}
                                                    </button>
                                                )}
                                                {pm.requiresAttachment && (
                                                    <Badge variant="outline" className="gap-1.5 border-amber-200 bg-amber-50 text-amber-700">
                                                        <Paperclip className="size-3" />
                                                        تتطلب إيصال
                                                    </Badge>
                                                )}
                                                {pm.isCash && (
                                                    <Badge variant="outline" className="gap-1.5 border-emerald-200 bg-emerald-50 text-emerald-700">
                                                        <Banknote className="size-3" />
                                                        نقدية
                                                    </Badge>
                                                )}
                                                {pm.isNetwork && (
                                                    <Badge variant="outline" className="gap-1.5 border-sky-200 bg-sky-50 text-sky-700">
                                                        <CreditCard className="size-3" />
                                                        شبكة
                                                    </Badge>
                                                )}
                                            </div>

                                            <div className="flex items-center gap-2">
                                                {/* The branch switch decides whether the method shows
                                                    in the POS; the super admin has no branch, so they
                                                    control the general status instead. */}
                                                {!isSuperAdmin && (
                                                    <Switch
                                                        checked={branchEnabledIds.includes(pm.id)}
                                                        onCheckedChange={(checked) => handleBranchToggle(pm.id, checked)}
                                                    />
                                                )}
                                                {pm.canEdit && (
                                                    <>
                                                        <Button variant="outline" size="sm" onClick={() => openEdit(pm)}>
                                                            <Pencil className="h-3.5 w-3.5" />
                                                        </Button>
                                                        <Button
                                                            variant="outline"
                                                            size="sm"
                                                            className="text-destructive hover:text-destructive"
                                                            onClick={() => setDeleting(pm)}
                                                        >
                                                            <Trash2 className="h-3.5 w-3.5" />
                                                        </Button>
                                                    </>
                                                )}
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    </TabsContent>

                    {/* ── Network devices & card types (Task 146) ─────────── */}
                    <TabsContent value="network-devices">
                        <NetworkDevicesTab
                            devices={networkDevices}
                            cardTypes={cardTypes}
                            paymentMethods={paymentMethods}
                            branches={loyaltyBranches}
                            isSuperAdmin={isSuperAdmin}
                            canManageDevices={canManageNetworkDevices}
                            canCreateCardTypes={canCreateCardTypes}
                        />
                    </TabsContent>

                    {/* ── Bank accounts (Task 187) ────────────────────────── */}
                    <TabsContent value="bank-accounts">
                        <BankAccountsTab
                            accounts={bankAccounts}
                            branches={loyaltyBranches}
                            paymentMethods={paymentMethods}
                            isSuperAdmin={isSuperAdmin}
                            canManage={canManageBankAccounts}
                        />
                    </TabsContent>

                    {/* ── Loyalty Program ──────────────────────────────── */}
                    <TabsContent value="loyalty">
                        {/* Task 52: the switch is tied to a specific branch, so the component is
                            mounted with the branch as its key in order to rebuild its form when it
                            is switched. */}
                        <LoyaltyTab
                            key={loyaltyBranchId ?? 'none'}
                            config={loyaltyConfig}
                            canConfigure={canConfigureLoyalty}
                            isSuperAdmin={isSuperAdmin}
                            branches={loyaltyBranches}
                            branchId={loyaltyBranchId}
                        />
                    </TabsContent>

                    {/* ── Inventory Alerts ─────────────────────────────── */}
                    <TabsContent value="inventory-alerts">
                        <div className="rounded-lg border p-6">
                            <h2 className="mb-4 text-lg font-semibold">تنبيهات المخزون</h2>
                            <form onSubmit={submitInventory} className="space-y-4">
                                <div className="space-y-1">
                                    <Label htmlFor="min-stock">الحد الأدنى للمخزون (تنبيه)</Label>
                                    <Input
                                        id="min-stock"
                                        type="number"
                                        min="0"
                                        value={inventoryForm.data.min_stock_alert_threshold}
                                        onChange={(e) => inventoryForm.setData('min_stock_alert_threshold', e.target.value)}
                                    />
                                    <p className="text-muted-foreground text-xs">يظهر تنبيه عندما يصل المخزون إلى هذه الكمية أو أقل.</p>
                                    <InputError message={inventoryForm.errors.min_stock_alert_threshold} />
                                </div>

                                {isSuperAdmin && (
                                    <div className="space-y-1">
                                        <Label htmlFor="stock-warning-pct">نسبة التنبيه فوق الحد الأدنى (%)</Label>
                                        <Input
                                            id="stock-warning-pct"
                                            type="number"
                                            min="0"
                                            value={inventoryForm.data.stock_warning_pct}
                                            onChange={(e) => inventoryForm.setData('stock_warning_pct', e.target.value)}
                                        />
                                        <p className="text-muted-foreground text-xs">
                                            يصير الرصيد أصفر حين يقترب من الحد الأدنى: حدٌّ 30 ونسبة 50% ⇒ أصفر من 31 إلى 45، وبرتقالي عند 30 فأقل.
                                        </p>
                                        <InputError message={inventoryForm.errors.stock_warning_pct} />
                                    </div>
                                )}

                                <Button type="submit" disabled={inventoryForm.processing}>
                                    {inventoryForm.processing ? 'جاري الحفظ...' : 'حفظ الإعدادات'}
                                </Button>
                            </form>
                        </div>
                    </TabsContent>
                </Tabs>
            </div>

            {/* Delete confirmation */}
            <Dialog open={!!deleting} onOpenChange={(open) => !open && setDeleting(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>تأكيد الحذف</DialogTitle>
                        <DialogDescription>
                            هل أنت متأكد من حذف طريقة الدفع "{deleting?.name}"؟ لا يمكن حذفها إذا كانت مرتبطة بفواتير.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeleting(null)}>
                            إلغاء
                        </Button>
                        <Button variant="destructive" onClick={handleDelete}>
                            حذف
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <PaymentMethodFormModal
                key={editing?.id ?? 'create'}
                open={pmFormOpen}
                onOpenChange={setPmFormOpen}
                branches={isSuperAdmin ? loyaltyBranches : null}
                paymentMethod={editing ?? undefined}
            />
        </AppLayout>
    );
}
