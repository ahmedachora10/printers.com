<?php

namespace App\Http\Controllers;

use App\Actions\Branch\UpdateBranchProfileAction;
use App\Actions\Setting\UpdateBranchPaymentMethodsAction;
use App\Actions\Setting\UpdateGeneralSettingsAction;
use App\Actions\Setting\UpdateInventoryAlertsAction;
use App\Actions\Setting\UpdateLoyaltyConfigAction;
use App\Http\Requests\Branch\UpdateBranchProfileRequest;
use App\Http\Requests\Setting\UpdateBranchPaymentMethodsRequest;
use App\Http\Requests\Setting\UpdateGeneralSettingsRequest;
use App\Http\Requests\Setting\UpdateInventoryAlertsRequest;
use App\Http\Requests\Setting\UpdateLoyaltyConfigRequest;
use App\Http\Resources\Branch\BranchResource;
use App\Http\Resources\City\CityResource;
use App\Http\Resources\PaymentMethod\PaymentMethodResource;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\CardType;
use App\Models\City;
use App\Models\LoyaltyConfig;
use App\Models\NetworkDevice;
use App\Models\PaymentMethod;
use App\Models\Setting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class AppSettingController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Setting::class);

        $user = auth()->user();
        $branchId = $user->branchId;
        $branch = $branchId ? Branch::find($branchId) : null;

        // Task 59/242: a branch sees the active general methods + those covering it (and its own
        // disabled ones — Task 240); the super admin sees all.
        $paymentMethods = PaymentMethod::query()
            ->with('branches:id,name')
            ->when(! $user->roleName->isSuperAdmin(), fn ($q) => $q->managedListFor((int) $branchId))
            ->orderBy('name')
            ->get();

        $enabledPaymentMethodIds = $branchId
            ? json_decode(Setting::get('enabled_payment_methods', $branchId, '[]'), true) ?? []
            : [];

        // Task 52: a super admin without a branch had nowhere to enable the loyalty program. They
        // now have a branch picker that loads and saves its settings, landing on the first branch
        // instead of an empty screen. Everyone else stays tied to their branch and does not see the
        // picker.
        $isSuperAdmin = $user->roleName->isSuperAdmin();

        $loyaltyBranches = $isSuperAdmin
            ? Branch::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
            : collect();

        $loyaltyBranchId = $isSuperAdmin
            ? $this->resolveLoyaltyBranchId($request, $loyaltyBranches)
            : $branchId;

        $loyaltyConfig = $loyaltyBranchId ? LoyaltyConfig::forBranch($loyaltyBranchId) : null;

        return Inertia::render('app-settings/index', [
            'generalSettings' => [
                'appName' => Setting::get('app_name', null, 'مركز الناسخ للطباعة'),
                'defaultVatPct' => Setting::get('default_vat_pct', null, '15.00'),
            ],
            // Only a branch's own manager gets the branch-data tab; super-admins
            // edit every branch on /branches instead.
            'branchProfile' => $branch && Gate::allows('update', $branch)
                ? new BranchResource($branch->load('city'))
                : null,
            'cities' => CityResource::collection(
                City::query()->where('is_active', true)->orderBy('name')->get()
            ),
            'inventoryAlerts' => [
                'minStockAlertThreshold' => Setting::get('min_stock_alert_threshold', $branchId, '10'),
                // Task 266: the shared alert percentage for colouring balances — super admin.
                'stockWarningPct' => Setting::get('stock_warning_pct', null, '50'),
            ],
            'paymentMethods' => PaymentMethodResource::collection($paymentMethods),
            'enabledPaymentMethodIds' => $enabledPaymentMethodIds,
            'canManagePaymentMethods' => Gate::allows('create', PaymentMethod::class),
            // Task 146 — network devices (own branch, or all for the super admin) and card types.
            'networkDevices' => NetworkDevice::query()
                ->with(['branch:id,name', 'paymentMethod:id,name'])
                ->when(! $isSuperAdmin, fn ($q) => $q->where('branch_id', $branchId))
                ->orderBy('branch_id')
                ->orderByDesc('is_default')
                ->orderBy('name')
                ->get()
                ->map(fn (NetworkDevice $d) => [
                    'id' => $d->id,
                    'branchId' => $d->branch_id,
                    'branchName' => $d->branch?->name,
                    'paymentMethodId' => $d->payment_method_id,
                    'paymentMethodName' => $d->paymentMethod?->name,
                    'name' => $d->name,
                    'number' => $d->number,
                    'isDefault' => $d->is_default,
                ]),
            // Task 243: what the branch sees (general + those covering it); the super admin sees
            // all.
            'cardTypes' => CardType::query()
                ->with('branches:id,name')
                ->visibleToBranch($isSuperAdmin ? null : $branchId)
                ->orderBy('id')
                ->get()
                ->map(fn (CardType $c) => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'branches' => $c->branches->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->values(),
                    'canEdit' => $user->can('update', $c),
                ]),
            'canCreateCardTypes' => $user->can('create', CardType::class),
            'canManageNetworkDevices' => Gate::allows('create', NetworkDevice::class),
            // Task 187 — the company's bank accounts (own branch, or all for the super admin).
            'bankAccounts' => BankAccount::query()
                ->with('branch:id,name')
                ->when(! $isSuperAdmin, fn ($q) => $q->where('branch_id', $branchId))
                ->orderBy('branch_id')
                ->orderBy('name')
                ->get()
                ->map(fn (BankAccount $a) => [
                    'id' => $a->id,
                    'branchId' => $a->branch_id,
                    'branchName' => $a->branch?->name,
                    'name' => $a->name,
                    'bankName' => $a->bank_name,
                    'ibanLast4' => $a->iban_last4,
                    'paymentMethodId' => $a->payment_method_id,
                ]),
            'canManageBankAccounts' => Gate::allows('create', BankAccount::class),
            'isSuperAdmin' => $isSuperAdmin,
            'loyaltyConfig' => $loyaltyConfig ? [
                'isActive' => (bool) $loyaltyConfig->is_active,
                'earningRate' => (float) $loyaltyConfig->earning_rate,
                'redemptionRate' => (float) $loyaltyConfig->redemption_rate,
                'minRedemptionPoints' => (int) $loyaltyConfig->min_redemption_points,
                'expiryMonths' => $loyaltyConfig->expiry_months,
                'bronzeThreshold' => (float) $loyaltyConfig->bronze_threshold,
                'silverThreshold' => (float) $loyaltyConfig->silver_threshold,
                'goldThreshold' => (float) $loyaltyConfig->gold_threshold,
                'bronzeDiscountPct' => (float) $loyaltyConfig->bronze_discount_pct,
                'silverDiscountPct' => (float) $loyaltyConfig->silver_discount_pct,
                'goldDiscountPct' => (float) $loyaltyConfig->gold_discount_pct,
            ] : null,
            'canConfigureLoyalty' => $user->hasPermission('configure-loyalty'),
            // Branches are passed to the super admin only — and the id is returned so the picker is
            // truthful about what is actually shown after correcting any value that is not an
            // existing branch.
            'loyaltyBranches' => $loyaltyBranches->map(fn (Branch $b) => [
                'id' => $b->id,
                'name' => $b->name,
            ])->values(),
            'loyaltyBranchId' => $loyaltyBranchId,
        ]);
    }

    /**
     * The branch shown in the loyalty tab for the super admin: the chosen one if it exists,
     * otherwise the first — so they face neither an empty screen nor a value that does not exist.
     *
     * @param  Collection<int, Branch>  $branches
     */
    private function resolveLoyaltyBranchId(Request $request, Collection $branches): ?int
    {
        $requested = $request->filled('loyaltyBranch') ? (int) $request->input('loyaltyBranch') : null;

        if ($requested !== null && $branches->contains('id', $requested)) {
            return $requested;
        }

        return $branches->first()?->id;
    }

    public function updateGeneral(UpdateGeneralSettingsRequest $request, UpdateGeneralSettingsAction $action): RedirectResponse
    {
        Gate::authorize('viewAny', Setting::class);

        $action->handle($request->validated(), auth()->user());

        return back()->with('success', 'تم حفظ الإعدادات العامة بنجاح');
    }

    public function updateBranchProfile(UpdateBranchProfileRequest $request, UpdateBranchProfileAction $action): RedirectResponse
    {
        $branchId = auth()->user()->branchId;

        abort_if($branchId === null, 403, 'لا يمكن تعديل بيانات الفرع بدون فرع محدد.');

        $branch = Branch::findOrFail($branchId);

        Gate::authorize('update', $branch);

        $action->handle($branch, $request->validated(), auth()->user());

        return back()->with('success', 'تم حفظ بيانات الفرع بنجاح');
    }

    public function updateInventoryAlerts(UpdateInventoryAlertsRequest $request, UpdateInventoryAlertsAction $action): RedirectResponse
    {
        Gate::authorize('viewAny', Setting::class);

        $action->handle($request->validated(), auth()->user()->branchId);

        return back()->with('success', 'تم حفظ إعدادات تنبيهات المخزون بنجاح');
    }

    public function updatePaymentMethods(UpdateBranchPaymentMethodsRequest $request, UpdateBranchPaymentMethodsAction $action): RedirectResponse
    {
        Gate::authorize('viewAny', Setting::class);

        $action->handle($request->validated()['enabled_ids'], auth()->user()->branchId);

        return back()->with('success', 'تم حفظ إعدادات طرق الدفع بنجاح');
    }

    public function updateLoyalty(UpdateLoyaltyConfigRequest $request, UpdateLoyaltyConfigAction $action): RedirectResponse
    {
        $data = $request->validated();

        // Task 52: `branch_id` only arrives from a super admin — the request drops it for anyone
        // else, so every branch manager stays confined to their branch whatever they send.
        $branchId = $data['branch_id'] ?? auth()->user()->branchId;
        unset($data['branch_id']);

        abort_if($branchId === null, 403, 'لا يمكن إعداد برنامج الولاء بدون فرع.');

        $action->handle($data, (int) $branchId);

        return back()->with('success', 'تم حفظ إعدادات برنامج الولاء بنجاح');
    }
}
