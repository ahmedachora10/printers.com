<?php

namespace App\Http\Controllers;

use App\Actions\AgentService\SyncAgentServiceCommissionsAction;
use App\Actions\BranchService\AttachBranchServiceAction;
use App\Actions\BranchService\BulkUpsertBranchServicesAction;
use App\Actions\BranchService\DetachBranchServiceAction;
use App\Actions\BranchService\SyncBranchServiceMaterialsAction;
use App\Actions\BranchService\UpdateBranchServiceAction;
use App\Actions\Product\ConvertServicesToProductsAction;
use App\Actions\UserService\SyncUserServiceCommissionsAction;
use App\Enums\Roles;
use App\Exports\BranchServicesExport;
use App\Exports\BranchServicesTemplateExport;
use App\Http\Controllers\Concerns\RunsExcelImports;
use App\Http\Requests\BranchService\BulkUpsertBranchServicesRequest;
use App\Http\Requests\BranchService\ConvertServicesToProductsRequest;
use App\Http\Requests\BranchService\StoreBranchServiceRequest;
use App\Http\Requests\BranchService\UpdateAgentCommissionsRequest;
use App\Http\Requests\BranchService\UpdateBranchServiceMaterialsRequest;
use App\Http\Requests\BranchService\UpdateBranchServiceRequest;
use App\Http\Requests\BranchService\UpdateEmployeeCommissionsRequest;
use App\Http\Requests\BranchService\UpdateSaleSettingsRequest;
use App\Http\Resources\BranchService\BranchServiceResource;
use App\Imports\BranchServicesImport;
use App\Models\Agent;
use App\Models\AgentService;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\Product;
use App\Models\ServiceTemplate;
use App\Models\User;
use App\Models\UserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BranchServiceController extends Controller
{
    use RunsExcelImports;

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', BranchService::class);

        $userBranch = $this->ownedBranch();

        $branchId = $userBranch->id;

        $query = BranchService::with(['serviceTemplate', 'branch', 'materials.product.unit'])
            ->where('branch_services.branch_id', $branchId);

        $query->filteredBy($request->only(['search', 'status']));

        // تاسك 82: نفس ترتيب قوالب الخدمات، فالشاشتان تعرضان الخدمات نفسها.
        $branchServices = $query
            ->join('service_templates', 'service_templates.id', '=', 'branch_services.service_template_id')
            ->orderBy('service_templates.sort_order')
            ->orderBy('service_templates.name')
            ->select('branch_services.*')
            ->paginate(20)
            ->withQueryString();

        // تاسك 236: خدمات الفرع وحده — العامة تصله باستيراد ملفٍّ من فرعٍ قائم
        // (فتُنشأ له نسخٌ خاصة) أو بربط السوبر أدمن.
        $serviceTemplates = ServiceTemplate::query()
            ->where('is_active', true)
            ->where('branch_id', $branchId)
            ->ordered()
            ->get(['id', 'name']);

        // Branch employees who can earn service commission, plus the per-employee
        // rates already set for the services on this page — so the service-side
        // editor can list every employee with their current rate.
        $employees = User::query()
            ->where('branch_id', $branchId)
            ->where('is_active', true)
            ->whereHas('roles', fn ($q) => $q->where('name', Roles::EMPLOYEE->value))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])
            ->values();

        $serviceIds = collect($branchServices->items())->pluck('id');

        $employeeCommissions = UserService::query()
            ->whereIn('branch_service_id', $serviceIds)
            ->get(['branch_service_id', 'user_id', 'commission_override_pct'])
            ->groupBy('branch_service_id')
            ->map(fn ($rows) => $rows->map(fn (UserService $r) => [
                'userId' => $r->user_id,
                'commissionPct' => (float) $r->commission_override_pct,
            ])->values());

        // تاسك 153: مناديب الفرع وعمولاتهم المحدَّدة لكل خدمة في هذه الصفحة.
        $agents = Agent::query()
            ->forBranch($branchId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Agent $a) => ['id' => $a->id, 'name' => $a->name])
            ->values();

        $agentCommissions = AgentService::groupedByService($serviceIds);

        // منتجات الفرع التي يجوز تعريفها خامةً لخدمة (تاسك 50). المنتج المسعّر
        // بالمتر المربع يُستهلك بالمتر، وغيره بوحدته — والتسمية تقول ذلك للمستخدم.
        $products = Product::query()
            ->where('branch_id', $branchId)
            ->where('is_active', true)
            ->with('unit:id,name')
            ->orderBy('name')
            ->get(['id', 'name', 'sku', 'unit_id', 'pricing_type'])
            ->map(fn (Product $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'unitName' => $p->is_sqm ? 'متر مربع' : $p->unit?->name,
                'isSqm' => (bool) $p->is_sqm,
            ])
            ->values();

        return Inertia::render('branch-services/index', [
            'branchServices' => BranchServiceResource::collection($branchServices),
            'serviceTemplates' => $serviceTemplates,
            'products' => $products,
            'userBranch' => ['id' => $userBranch->id, 'name' => $userBranch->name],
            'employees' => $employees,
            'employeeCommissions' => $employeeCommissions,
            'agents' => $agents,
            'agentCommissions' => $agentCommissions,
            'filters' => $request->only(['search', 'status']),
        ]);
    }

    public function store(StoreBranchServiceRequest $request, AttachBranchServiceAction $action): RedirectResponse
    {
        Gate::authorize('create', BranchService::class);

        $action->handle($request->validated());

        return back(fallback: route($this->redirectRoute()));
    }

    public function update(UpdateBranchServiceRequest $request, BranchService $branchService, UpdateBranchServiceAction $action): RedirectResponse
    {
        Gate::authorize('update', $branchService);

        $action->handle($branchService, $request->validated());

        return back(fallback: route($this->redirectRoute()));
    }

    public function destroy(BranchService $branchService, DetachBranchServiceAction $action): RedirectResponse
    {
        Gate::authorize('delete', $branchService);

        $action->handle($branchService);

        return back(fallback: route($this->redirectRoute()));
    }

    /**
     * «تحويل إلى منتجات» (أجوبة العميل، 5 ديسمبر 2026): كل خدمة محدَّدة تصير
     * منتج مخزون — الصف نفسه، فتبقى عمولاتها وفواتيرها. الصلاحية لكل صف في الطلب.
     */
    public function convertToProducts(ConvertServicesToProductsRequest $request, ConvertServicesToProductsAction $action): RedirectResponse
    {
        $products = $action->handle($request->validated('rows'));

        return back()->with('success', 'تم تحويل '.count($products).' خدمة إلى منتجات — تُدار الآن من شاشة المنتجات');
    }

    /** إعدادات البيع للمنتج المربوط — من شاشة المنتجات (السؤال 4). */
    public function updateSaleSettings(UpdateSaleSettingsRequest $request, BranchService $branchService): RedirectResponse
    {
        Gate::authorize('update', $branchService);

        $branchService->update($request->validated());

        return back()->with('success', 'تم حفظ إعدادات البيع');
    }

    /** ربط/تعديل القالب على عدّة فروع من نافذة «إدارة فروع القالب» (سوبر أدمن). */
    public function bulkUpsert(BulkUpsertBranchServicesRequest $request, ServiceTemplate $serviceTemplate, BulkUpsertBranchServicesAction $action): RedirectResponse
    {
        Gate::authorize('create', BranchService::class);

        $action->handle(
            $serviceTemplate,
            array_map('intval', $request->validated('branch_ids')),
            $request->validated('fields'),
            Arr::except($request->validated(), ['branch_ids', 'fields']),
        );

        return back()->with('success', 'تم تطبيق الشروط على الفروع المحدّدة');
    }

    /** فصل القالب عن عدّة فروع دفعةً واحدة — بنفس قاعدة الفصل الفردي. */
    public function bulkDestroy(Request $request, ServiceTemplate $serviceTemplate, DetachBranchServiceAction $action): RedirectResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'min:1'], 'ids.*' => ['integer']])['ids'];

        DB::transaction(function () use ($serviceTemplate, $ids, $action): void {
            foreach (BranchService::where('service_template_id', $serviceTemplate->id)->whereIn('id', $ids)->get() as $service) {
                Gate::authorize('delete', $service);
                $action->handle($service);
            }
        });

        return back()->with('success', 'تم فصل الفروع المحدّدة');
    }

    /**
     * تاسك 50: خامات المخزون لهذه الخدمة. القائمة المرسلة هي القائمة كاملة —
     * ما لم يَرِد فيها يُحذف من التعريف (ولا يمسّ ذلك حركات المخزون السابقة).
     */
    public function updateMaterials(
        UpdateBranchServiceMaterialsRequest $request,
        BranchService $branchService,
        SyncBranchServiceMaterialsAction $action,
    ): RedirectResponse {
        Gate::authorize('update', $branchService);

        $action->handle($branchService, array_map(fn (array $row) => [
            'product_id' => (int) $row['product_id'],
            'qty_per_unit' => (float) $row['qty_per_unit'],
            'waste_pct' => (float) ($row['waste_pct'] ?? 0),
        ], $request->validated('materials')));

        return back()->with('success', 'تم تحديث خامات الخدمة بنجاح');
    }

    /**
     * Set per-employee commission rates for this service. An employee sent with a
     * null rate is cleared back to 0% commission for the service.
     */
    public function updateEmployeeCommissions(
        UpdateEmployeeCommissionsRequest $request,
        BranchService $branchService,
        SyncUserServiceCommissionsAction $action,
    ): RedirectResponse {
        Gate::authorize('update', $branchService);

        $pairs = array_map(fn (array $row) => [
            'user_id' => (int) $row['user_id'],
            'branch_service_id' => $branchService->id,
            'commission_pct' => isset($row['commission_pct']) ? (float) $row['commission_pct'] : null,
        ], $request->validated('commissions'));

        $action->handle($pairs);

        return back()->with('success', 'تم تحديث عمولات الموظفين بنجاح');
    }

    /** تاسك 153: عمولة كل مندوب على هذه الخدمة — تُقفل على الموظف في نقطة البيع. */
    public function updateAgentCommissions(
        UpdateAgentCommissionsRequest $request,
        BranchService $branchService,
        SyncAgentServiceCommissionsAction $action,
    ): RedirectResponse {
        Gate::authorize('update', $branchService);

        $action->handle(array_map(
            fn (array $row) => [...$row, 'branch_service_id' => $branchService->id],
            $request->validated('commissions'),
        ));

        return back()->with('success', 'تم تحديث عمولات المناديب بنجاح');
    }

    /** ورقتا الخدمات وعمولات الموظفين لهذا الفرع — انظر BranchServicesExport. */
    public function export(Request $request): BinaryFileResponse
    {
        Gate::authorize('viewAny', BranchService::class);

        return Excel::download(
            new BranchServicesExport($this->ownedBranch()->id, $request->only(['search', 'status'])),
            'branch-services-'.now()->format('Y-m-d').'.xlsx',
        );
    }

    public function importPreview(Request $request): JsonResponse
    {
        Gate::authorize('create', BranchService::class);

        $branchId = $this->ownedBranch()->id;

        return $this->previewImport($request, fn (bool $dryRun) => new BranchServicesImport($branchId, $dryRun));
    }

    public function import(Request $request): JsonResponse
    {
        Gate::authorize('create', BranchService::class);

        $branchId = $this->ownedBranch()->id;

        return $this->commitImport($request, fn (bool $dryRun) => new BranchServicesImport($branchId, $dryRun));
    }

    public function importTemplate(): BinaryFileResponse
    {
        Gate::authorize('create', BranchService::class);

        return Excel::download(new BranchServicesTemplateExport, 'branch-services-template.xlsx');
    }

    /**
     * الفرع الذي تعمل عليه الشاشة كلّها: فرعُ مديرِها. ومن لا فرع يملكه لا شيء
     * له هنا يراه أو يستورد إليه — والسوبر أدمن يصل الخدمات من شاشة القوالب.
     */
    private function ownedBranch(): Branch
    {
        $branch = Auth::user()->branchManager;

        abort_unless($branch !== null, 403, 'No owned branch found.');

        return $branch;
    }

    private function redirectRoute(): string
    {
        return Auth::user()->roleName->isSuperAdmin()
            ? 'service-templates.index'
            : 'branch-services.index';
    }
}
