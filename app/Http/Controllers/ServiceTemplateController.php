<?php

namespace App\Http\Controllers;

use App\Actions\BranchService\BuildServiceCommissionEditorsAction;
use App\Actions\Product\ConvertServicesToProductsAction;
use App\Actions\ServiceTemplate\CreateServiceTemplateAction;
use App\Actions\ServiceTemplate\DeleteServiceTemplateAction;
use App\Actions\ServiceTemplate\DuplicateServiceTemplateAction;
use App\Actions\ServiceTemplate\ReorderServiceTemplatesAction;
use App\Actions\ServiceTemplate\UpdateServiceTemplateAction;
use App\Http\Requests\ServiceTemplate\ReorderServiceTemplatesRequest;
use App\Http\Requests\ServiceTemplate\StoreServiceTemplateRequest;
use App\Http\Requests\ServiceTemplate\UpdateServiceTemplateRequest;
use App\Http\Resources\ServiceTemplate\ServiceTemplateResource;
use App\Models\Branch;
use App\Models\ServiceTemplate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ServiceTemplateController extends Controller
{
    public function index(Request $request, BuildServiceCommissionEditorsAction $editors): Response
    {
        Gate::authorize('viewAny', ServiceTemplate::class);

        $templates = ServiceTemplate::query()
            // A linked product's template is managed from the products screen — it does not show
            // here.
            ->whereNotExists(fn ($q) => $q->from('branch_services')
                ->whereColumn('branch_services.service_template_id', 'service_templates.id')
                ->whereNotNull('branch_services.product_id'))
            ->with(['branches', 'branch:id,name'])
            ->when(
                $request->input('search'),
                fn ($q) => $q->where('name', 'like', '%'.$request->input('search').'%')
            )
            ->when(
                $request->filled('status'),
                fn ($q) => $q->where('is_active', $request->boolean('status'))
            )
            ->ordered()
            ->paginate(15);

        $branches = Branch::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        $serviceIds = $templates->getCollection()
            ->flatMap(fn (ServiceTemplate $t) => $t->branches->pluck('pivot.id'));

        return Inertia::render('service-templates/index', [
            'templates' => ServiceTemplateResource::collection($templates),
            'branches' => $branches,
            ...$editors->handle($branches->pluck('id'), $serviceIds),
            // "Convert to product" for one of the template's branches — requested when the dialog
            // opens.
            'convertOptions' => Inertia::optional(fn () => ConvertServicesToProductsAction::options($request->integer('convert_branch'))),
            'filters' => [
                'search' => $request->input('search'),
                'status' => $request->input('status'),
            ],
        ]);
    }

    /**
     * Task 45: reached by the super admin and branch managers alike. What the super admin creates
     * is a general service (`branch_id = null`), and what a branch manager creates belongs to their
     * branch, invisible to others — the branch is read from the user, not the request.
     */
    public function store(StoreServiceTemplateRequest $request, CreateServiceTemplateAction $action): RedirectResponse
    {
        Gate::authorize('create', ServiceTemplate::class);

        $user = $request->user();
        $isBranchAdmin = $user->roleName?->isBranchAdmin() === true;

        // A branch manager who owns no branch does not create a general service by mistake.
        abort_if($isBranchAdmin && $user->branchId === null, 403, 'No owned branch found.');

        $action->handle([
            ...$request->validated(),
            'branch_id' => $isBranchAdmin ? $user->branchId : null,
        ]);

        return back(fallback: route($isBranchAdmin ? 'branch-services.index' : 'service-templates.index'));
    }

    public function update(UpdateServiceTemplateRequest $request, ServiceTemplate $serviceTemplate, UpdateServiceTemplateAction $action): RedirectResponse
    {
        Gate::authorize('update', $serviceTemplate);

        $action->handle($serviceTemplate, $request->validated());

        return back(fallback: route('service-templates.index'));
    }

    /**
     * Task 82: manual display order. Only the visible page's order arrives, and the action places
     * it in its positions of the overall sequence — so the order is global, not within the page.
     */
    public function reorder(ReorderServiceTemplatesRequest $request, ReorderServiceTemplatesAction $action): RedirectResponse
    {
        $ids = array_map('intval', $request->validated('ids'));

        // Every reordered row is an edited row: the policy is checked on each.
        foreach (ServiceTemplate::query()->whereKey($ids)->get() as $template) {
            Gate::authorize('update', $template);
        }

        $action->handle($ids);

        return back(fallback: route('service-templates.index'));
    }

    /**
     * Task 83: a copy of the template with its branches and terms. Created inactive, and the UI
     * opens its editor immediately so the user names it before it reaches the POS.
     */
    public function duplicate(ServiceTemplate $serviceTemplate, DuplicateServiceTemplateAction $action): RedirectResponse
    {
        Gate::authorize('duplicate', $serviceTemplate);

        $copy = $action->handle($serviceTemplate);

        return back(fallback: route('service-templates.index'))
            ->with('success', "تم إنشاء نسخة «{$copy->name}» — عدّل اسمها ثم فعّلها");
    }

    public function destroy(ServiceTemplate $serviceTemplate, DeleteServiceTemplateAction $action): RedirectResponse
    {
        Gate::authorize('delete', $serviceTemplate);

        $action->handle($serviceTemplate);

        return back(fallback: route('service-templates.index'));
    }
}
