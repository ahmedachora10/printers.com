<?php

namespace App\Http\Controllers;

use App\Actions\AgentService\SyncAgentServiceCommissionsAction;
use App\Actions\User\CreateUserAction;
use App\Actions\User\DeleteUserAction;
use App\Actions\User\UpdateUserAction;
use App\Actions\UserService\SyncUserServiceCommissionsAction;
use App\Enums\ProductPermissionEnum;
use App\Enums\Roles;
use App\Http\Requests\User\StoreUserRequest;
use App\Http\Requests\User\UpdateUserAgentCommissionsRequest;
use App\Http\Requests\User\UpdateUserRequest;
use App\Http\Requests\User\UpdateUserServiceCommissionsRequest;
use App\Http\Resources\User\UserResource;
use App\Models\AgentService;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\CommissionLedger;
use App\Models\ProductInvoice;
use App\Models\SalaryChange;
use App\Models\ServiceInvoice;
use App\Models\User;
use App\Models\UserService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', User::class);

        $actor = Auth::user();
        $isSuper = $actor->roleName->isSuperAdmin();

        $users = User::query()
            ->with(['roles', 'permissions', 'branch', 'salaryChanges'])
            ->when(! $isSuper, fn ($q) => $q
                ->where('branch_id', $actor->branchId)
                ->whereHas('roles', fn ($r) => $r->whereNotIn('name', [
                    Roles::SUPER_ADMIN->value,
                    Roles::BRANCH_ADMIN->value,
                ])))
            ->when($request->filled('search'), fn ($q) => $q->where(function ($q) use ($request) {
                $search = $request->input('search');
                $q->where('name', 'like', '%'.$search.'%')
                    ->orWhere('username', 'like', '%'.$search.'%')
                    ->orWhere('email', 'like', '%'.$search.'%');
            }))
            ->when($request->filled('role'), fn ($q) => $q->whereHas('roles', fn ($r) => $r->whereIn('name', (array) $request->input('role'))))
            ->when($request->filled('status'), fn ($q) => $q->where('is_active', (bool) $request->input('status')))
            // Only super-admins see users across branches, so only they can filter by branch.
            ->when($isSuper && $request->filled('branch'), fn ($q) => $q->whereIn('branch_id', (array) $request->input('branch')))
            ->orderBy('name')
            ->paginate(12)
            ->withQueryString();

        return Inertia::render('users/index', [
            'users' => UserResource::collection($users),
            'roles' => $this->assignableRoles($isSuper),
            'branches' => $isSuper
                ? Branch::query()->active()->orderBy('name')->get(['id', 'name'])
                : [],
            'isSuperAdmin' => $isSuper,
            'filters' => [
                'search' => $request->input('search'),
                'role' => array_values((array) $request->input('role', [])),
                'status' => $request->input('status'),
                'branch' => $isSuper ? array_values((array) $request->input('branch', [])) : [],
            ],
        ]);
    }

    public function show(User $user): Response
    {
        Gate::authorize('view', $user);

        $user->load(['roles', 'permissions', 'branch', 'salaryChanges']);

        $isSuper = Auth::user()->roleName->isSuperAdmin();

        return Inertia::render('users/show', [
            'user' => new UserResource($user),
            // Task 257: the salary record, newest first — with future ones visible before they take
            // effect.
            'salaryHistory' => $user->salaryChanges->reverse()->map(fn (SalaryChange $change) => [
                'id' => $change->id,
                'month' => substr($change->effective_from, 0, 7),
                'salary' => (float) $change->salary,
            ])->values(),
            'commissionSummary' => $this->commissionSummary($user),
            'salesSummary' => $this->salesSummary($user),
            'commissionHistory' => $this->recentCommissionLedger($user),
            'invoiceHistory' => $this->recentInvoices($user),
            'serviceCommissions' => $this->serviceCommissions($user),
            'roles' => $this->assignableRoles($isSuper),
            'branches' => $isSuper
                ? Branch::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                : [],
            'isSuperAdmin' => $isSuper,
        ]);
    }

    public function store(StoreUserRequest $request, CreateUserAction $action): RedirectResponse
    {
        Gate::authorize('create', User::class);

        $action->handle($request->validated());

        return back(fallback: route('users.index'))->with('success', 'تم إضافة المستخدم بنجاح');
    }

    public function update(UpdateUserRequest $request, User $user, UpdateUserAction $action): RedirectResponse
    {
        Gate::authorize('update', $user);

        $action->handle($user, $request->validated());

        return back(fallback: route('users.index'))->with('success', 'تم تحديث المستخدم بنجاح');
    }

    /**
     * The employee's branch services with their personal commission rate, as JSON.
     * Used to lazily populate the service-commissions modal from the users list.
     */
    public function showServiceCommissions(User $user): JsonResponse
    {
        Gate::authorize('update', $user);

        return response()->json([
            'serviceCommissions' => $this->serviceCommissions($user),
        ]);
    }

    /**
     * Set the employee's per-service commission rates. A service omitted (or sent
     * with a null rate) leaves the employee on 0% commission for it.
     */
    public function updateServiceCommissions(
        UpdateUserServiceCommissionsRequest $request,
        User $user,
        SyncUserServiceCommissionsAction $action,
    ): RedirectResponse {
        Gate::authorize('update', $user);

        $pairs = array_map(fn (array $row) => [
            'user_id' => $user->id,
            'branch_service_id' => (int) $row['branch_service_id'],
            'commission_pct' => isset($row['commission_pct']) ? (float) $row['commission_pct'] : null,
            'commission_amount' => isset($row['commission_amount']) ? (float) $row['commission_amount'] : null,
        ], $request->validated('commissions'));

        $action->handle($pairs);

        return back()->with('success', 'تم تحديث عمولات الخدمات بنجاح');
    }

    /**
     * The agent's commission on each service in the branches (agent_branch) the requester manages —
     * the other side of the "agent commissions" dialog on the services page, over the same table.
     */
    public function showAgentCommissions(User $user): JsonResponse
    {
        Gate::authorize('update', $user);
        abort_unless($user->isAgent(), 404);

        $terms = AgentService::query()->where('agent_id', $user->id)->get()->keyBy('branch_service_id');

        $services = BranchService::query()
            ->whereIn('branch_id', $user->agentBranchIdsManagedBy(Auth::user()))
            ->where('is_active', true)
            ->with(['serviceTemplate:id,name,sort_order', 'branch:id,name'])
            ->get()
            ->filter(fn (BranchService $bs) => $bs->serviceTemplate !== null)
            // Client answers (question 5): each branch's products after its services, in a section
            // of their own.
            ->sortBy([['branch_id', 'asc'], [fn (BranchService $bs) => $bs->product_id !== null, 'asc'], [fn (BranchService $bs) => $bs->serviceTemplate->sort_order, 'asc']])
            ->map(fn (BranchService $bs) => [
                'branchServiceId' => $bs->id,
                'branchName' => $bs->branch?->name,
                'serviceName' => $bs->serviceTemplate->name,
                'measured' => $bs->pricing_type?->isMeasured() === true,
                'isProduct' => $bs->product_id !== null,
                'type' => $terms->get($bs->id)?->commission_type->value,
                'value' => $terms->has($bs->id) ? (float) $terms[$bs->id]->commission_value : null,
            ])
            ->values();

        return response()->json(['agentCommissions' => $services]);
    }

    public function updateAgentCommissions(
        UpdateUserAgentCommissionsRequest $request,
        User $user,
        SyncAgentServiceCommissionsAction $action,
    ): RedirectResponse {
        Gate::authorize('update', $user);
        abort_unless($user->isAgent(), 404);

        $action->handle(array_map(
            fn (array $row) => [...$row, 'agent_id' => $user->id],
            $request->validated('commissions'),
        ));

        return back()->with('success', 'تم تحديث عمولات المندوب بنجاح');
    }

    public function destroy(User $user, DeleteUserAction $action): RedirectResponse
    {
        Gate::authorize('delete', $user);

        $action->handle($user);

        return back(fallback: route('users.index'))->with('success', 'تم حذف المستخدم بنجاح');
    }

    public function toggleStatus(User $user, UpdateUserAction $action): RedirectResponse
    {
        Gate::authorize('update', $user);

        $action->handle($user, ['is_active' => ! $user->is_active]);

        return back(fallback: route('users.index'))->with('success', 'تم تحديث حالة المستخدم بنجاح');
    }

    /**
     * Aggregate the append-only commission ledger for a user.
     *
     * @return array{totalEarned: float, totalPaid: float, pending: float}
     */
    private function commissionSummary(User $user): array
    {
        $row = CommissionLedger::query()
            ->where('user_id', $user->id)
            ->selectRaw(
                'COALESCE(SUM(amount), 0) as total_earned,
                COALESCE(SUM(CASE WHEN paid_at IS NOT NULL THEN amount ELSE 0 END), 0) as total_paid'
            )
            ->first();

        $totalEarned = (float) ($row->total_earned ?? 0);
        $totalPaid = (float) ($row->total_paid ?? 0);

        return [
            'totalEarned' => $totalEarned,
            'totalPaid' => $totalPaid,
            'pending' => max(0, $totalEarned - $totalPaid),
        ];
    }

    /**
     * Counts and totals of invoices created by the user (excluding cancelled).
     *
     * @return array{serviceCount: int, serviceTotal: float, productCount: int, productTotal: float}
     */
    private function salesSummary(User $user): array
    {
        $summary = [
            'serviceCount' => 0,
            'serviceTotal' => 0.0,
            'productCount' => 0,
            'productTotal' => 0.0,
        ];

        /** @var array<class-string<Model>, string> $sources */
        $sources = [
            ServiceInvoice::class => 'service',
            ProductInvoice::class => 'product',
        ];

        foreach ($sources as $model => $type) {
            $row = $model::query()
                ->where('user_id', $user->id)
                ->where('status', '<>', 'cancelled')
                ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(total_amount), 0) as total')
                ->first();

            $summary[$type.'Count'] = (int) ($row->cnt ?? 0);
            $summary[$type.'Total'] = (float) ($row->total ?? 0);
        }

        return $summary;
    }

    /**
     * Latest invoices created by the user, newest first.
     *
     * @return list<array<string, mixed>>
     */
    private function recentInvoices(User $user): array
    {
        $invoices = [];

        /** @var array<class-string<Model>, string> $sources */
        $sources = [
            ServiceInvoice::class => 'service',
            ProductInvoice::class => 'product',
        ];

        foreach ($sources as $model => $type) {
            $rows = $model::query()
                ->where('user_id', $user->id)
                ->orderByDesc('created_at')
                ->limit(10)
                ->get(['id', 'invoice_number', 'total_amount', 'status', 'created_at'])
                ->map(fn ($r) => array_merge($r->toArray(), ['type' => $type]))
                ->all();

            $invoices = array_merge($invoices, $rows);
        }

        usort($invoices, fn ($a, $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));

        return array_slice($invoices, 0, 10);
    }

    /**
     * Latest commission ledger entries for the user, newest first.
     *
     * @return list<array<string, mixed>>
     */
    private function recentCommissionLedger(User $user): array
    {
        return CommissionLedger::query()
            ->where('user_id', $user->id)
            ->orderByDesc('earned_at')
            ->limit(10)
            ->get(['id', 'amount', 'source_type', 'earned_at', 'paid_at'])
            ->toArray();
    }

    /**
     * The employee's branch services with their personal commission rate. A
     * service with no row reports a null rate (i.e. 0% until explicitly set).
     *
     * @return list<array{branchServiceId: int, serviceName: string, baseCommissionPct: float, commissionPct: float|null, commissionAmount: float|null, isProduct: bool}>
     */
    private function serviceCommissions(User $user): array
    {
        if ($user->branch_id === null) {
            return [];
        }

        $overrides = UserService::query()
            ->where('user_id', $user->id)
            ->get(['branch_service_id', 'commission_override_pct', 'commission_amount'])
            ->keyBy('branch_service_id');

        return BranchService::query()
            ->where('branch_id', $user->branch_id)
            ->where('is_active', true)
            ->with('serviceTemplate:id,name')
            ->get()
            ->map(fn (BranchService $bs) => [
                'branchServiceId' => $bs->id,
                'serviceName' => $bs->serviceTemplate?->name,
                'baseCommissionPct' => (float) $bs->base_commission_pct,
                'commissionPct' => $overrides->has($bs->id) ? (float) $overrides[$bs->id]->commission_override_pct : null,
                'commissionAmount' => ($amount = $overrides->get($bs->id)?->commission_amount) !== null ? (float) $amount : null,
                // Client answers (question 5): products in a section of their own.
                'isProduct' => $bs->product_id !== null,
            ])
            ->filter(fn (array $row) => $row['serviceName'] !== null)
            ->values()
            ->all();
    }

    /**
     * @return list<array{value: string, label: string, permissions?: list<array{value: string, label: string}>}>
     */
    private function assignableRoles(bool $isSuper): array
    {
        $roles = $isSuper
            ? Roles::cases()
            : [Roles::AUDITOR, Roles::ACCOUNTANT, Roles::PRODUCTS_MANAGER, Roles::EMPLOYEE, Roles::AGENT];

        return array_map(fn (Roles $role) => [
            'value' => $role->value,
            'label' => $role->label(),
            // Task 312: the checkboxes the super admin grants from in the user form.
            ...($isSuper && $role->isProductsManager() ? ['permissions' => array_map(
                fn (ProductPermissionEnum $p) => ['value' => $p->value, 'label' => $p->label()],
                ProductPermissionEnum::cases(),
            )] : []),
        ], $roles);
    }
}
