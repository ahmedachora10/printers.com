<?php

namespace App\Http\Controllers;

use App\Enums\DeliveryProviderTypeEnum;
use App\Enums\DeliveryZoneTypeEnum;
use App\Http\Resources\Shipping\DeliveryProviderResource;
use App\Http\Resources\Shipping\DeliveryZoneResource;
use App\Models\Branch;
use App\Models\DeliveryProvider;
use App\Models\DeliveryZone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Task 93 — the delivery screen: providers and zones on one page with two tabs.
 *
 * A page of its own rather than a tab in `/app-settings`: zones are a price table that gets
 * reviewed and edited, not a setting adjusted once.
 *
 * Reading is here and writing in the provider and zone controllers — each is a resource in its own
 * right with its policy and requests, and the screen only gathers their display.
 */
class ShippingController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', DeliveryProvider::class);

        $user = $request->user();
        $isSuperAdmin = (bool) $user?->roleName->isSuperAdmin();

        // The super admin reads all branches unless they pick one; a branch manager is bound to
        // theirs whatever they send — the branch is read from the user, not the query.
        $branchId = $isSuperAdmin
            ? ($request->filled('branch_id') ? (int) $request->input('branch_id') : null)
            : $user?->branchId;

        $providers = DeliveryProvider::query()
            ->with('branch:id,name')
            ->when($branchId, fn ($q, $id) => $q->where('branch_id', $id))
            ->orderBy('name')
            ->get();

        $zones = DeliveryZone::query()
            ->with('branch:id,name')
            ->when($branchId, fn ($q, $id) => $q->where('branch_id', $id))
            ->ordered()
            ->get();

        return Inertia::render('shipping/index', [
            'providers' => DeliveryProviderResource::collection($providers),
            'zones' => DeliveryZoneResource::collection($zones),
            'providerTypes' => $this->options(DeliveryProviderTypeEnum::cases()),
            'zoneTypes' => $this->options(DeliveryZoneTypeEnum::cases()),
            'canManage' => Gate::allows('create', DeliveryProvider::class),
            'isSuperAdmin' => $isSuperAdmin,
            // The branch picker is for the super admin only: the column is mandatory and they have
            // no branch, so they must pick one before adding.
            'branches' => $isSuperAdmin
                ? Branch::query()->orderBy('name')->get(['id', 'name'])
                : [],
            'filters' => [
                'branch_id' => $request->input('branch_id'),
            ],
        ]);
    }

    /**
     * @param  array<int, DeliveryProviderTypeEnum|DeliveryZoneTypeEnum>  $cases
     * @return array<int, array{value: string, label: string}>
     */
    private function options(array $cases): array
    {
        return array_map(fn ($case) => [
            'value' => $case->value,
            'label' => $case->label(),
        ], $cases);
    }
}
