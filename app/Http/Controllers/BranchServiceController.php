<?php

namespace App\Http\Controllers;

use App\Actions\AgentService\SyncAgentServiceCommissionsAction;
use App\Actions\BranchService\AttachBranchServiceAction;
use App\Actions\BranchService\BuildServiceCommissionEditorsAction;
use App\Actions\BranchService\BulkUpdateBranchServicesAction;
use App\Actions\BranchService\BulkUpsertBranchServicesAction;
use App\Actions\BranchService\DetachBranchServiceAction;
use App\Actions\BranchService\SyncBranchServiceMaterialsAction;
use App\Actions\BranchService\UpdateBranchServiceAction;
use App\Actions\Product\ConvertServicesToProductsAction;
use App\Actions\UserService\SyncUserServiceCommissionsAction;
use App\Exports\BranchServicesExport;
use App\Exports\BranchServicesTemplateExport;
use App\Http\Controllers\Concerns\RunsExcelImports;
use App\Http\Requests\BranchService\BulkBranchServicesRequest;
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
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\ServiceTemplate;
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

    public function index(Request $request, BuildServiceCommissionEditorsAction $buildEditors): Response
    {
        Gate::authorize('viewAny', BranchService::class);

        $userBranch = $this->ownedBranch();

        $branchId = $userBranch->id;

        $query = BranchService::with(['serviceTemplate', 'branch', 'materials.product.unit'])
            ->servicesOnly()
            ->where('branch_services.branch_id', $branchId);

        $query->filteredBy($request->only(['search', 'status']));

        // Task 82: the same order as the service templates, since both screens show the same
        // services.
        $branchServices = $query
            ->join('service_templates', 'service_templates.id', '=', 'branch_services.service_template_id')
            ->orderBy('service_templates.sort_order')
            ->orderBy('service_templates.name')
            ->select('branch_services.*')
            ->paginate(20)
            ->withQueryString();

        // Task 236: the branch's own services only — general ones reach it by importing a file from
        // an existing branch (which creates its own copies) or by a super admin linking them.
        $serviceTemplates = ServiceTemplate::query()
            ->where('is_active', true)
            ->where('branch_id', $branchId)
            ->ordered()
            ->get(['id', 'name']);

        $serviceIds = collect($branchServices->items())->pluck('id');
        $editors = $buildEditors->handle([$branchId], $serviceIds);

        return Inertia::render('branch-services/index', [
            'branchServices' => BranchServiceResource::collection($branchServices),
            'serviceTemplates' => $serviceTemplates,
            ...ConvertServicesToProductsAction::options($branchId),
            'userBranch' => ['id' => $userBranch->id, 'name' => $userBranch->name],
            'employees' => $editors['branchEmployees']->get($branchId, collect()),
            'employeeCommissions' => $editors['employeeCommissions'],
            'agents' => $editors['branchAgents']->get($branchId, collect()),
            'agentCommissions' => $editors['agentCommissions'],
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

    /** Bulk edit of the selected services: `preview` returns the changes without writing them. */
    public function bulk(BulkBranchServicesRequest $request, BulkUpdateBranchServicesAction $action): JsonResponse|RedirectResponse
    {
        $services = BranchService::with('branch')->findMany($request->validated('ids'));
        $services->each(fn (BranchService $service) => Gate::authorize('update', $service));

        $rows = $action->handle($services, $request->validated(), ! $request->boolean('preview'));

        return $request->boolean('preview')
            ? response()->json(['rows' => $rows])
            : back()->with('success', 'تم تطبيق التعديل على '.count($rows).' خدمة');
    }

    /** A click on the status badge — the bulk action on one row, so the disabled-template rule holds. */
    public function toggleStatus(BranchService $branchService, BulkUpdateBranchServicesAction $action): RedirectResponse
    {
        Gate::authorize('update', $branchService);

        $action->handle($branchService->newCollection([$branchService]), ['action' => $branchService->is_active ? 'deactivate' : 'activate'], true);

        return back(fallback: route('branch-services.index'))->with('success', 'تم تحديث حالة الخدمة بنجاح');
    }

    /**
     * "Convert to products" (client answers, 5 December 2026): each selected service becomes a
     * stock product — the same row, so its commissions and invoices stay. Authorization is per row,
     * in the request.
     */
    public function convertToProducts(ConvertServicesToProductsRequest $request, ConvertServicesToProductsAction $action): RedirectResponse
    {
        $products = $action->handle($request->validated('rows'));

        return back()->with('success', 'تم تحويل '.count($products).' خدمة إلى منتجات — تُدار الآن من شاشة المنتجات');
    }

    /** Selling settings of the linked product — from the products screen (question 4). */
    public function updateSaleSettings(UpdateSaleSettingsRequest $request, BranchService $branchService): RedirectResponse
    {
        Gate::authorize('update', $branchService);

        $branchService->update($request->validated());

        return back()->with('success', 'تم حفظ إعدادات البيع');
    }

    /**
     * Attach/update the template on several branches from the "manage template branches" dialog
     * (super admin).
     */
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

    /** Detach the template from several branches at once — under the same rule as a single detach. */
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
     * Task 50: this service's stock materials. The submitted list is the complete list — whatever
     * is not in it is removed from the definition (without touching earlier stock movements).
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
            'commission_amount' => isset($row['commission_amount']) ? (float) $row['commission_amount'] : null,
        ], $request->validated('commissions'));

        $action->handle($pairs);

        return back()->with('success', 'تم تحديث عمولات الموظفين بنجاح');
    }

    /** Task 153: each agent's commission on this service — locked for the employee in the POS. */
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

    /** This branch's services and employee commissions sheets — see BranchServicesExport. */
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
     * The branch the whole screen works on: its manager's. Whoever owns no branch has nothing here
     * to see or import into — and the super admin reaches services from the templates screen.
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
