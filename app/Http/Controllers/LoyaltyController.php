<?php

namespace App\Http\Controllers;

use App\Enums\CustomerTierEnum;
use App\Http\Controllers\Concerns\BuildsPagedProps;
use App\Models\Branch;
use App\Models\CustomerBranch;
use App\Models\LoyaltyConfig;
use App\Models\LoyaltyTransaction;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class LoyaltyController extends Controller
{
    use BuildsPagedProps;

    private const TRANSACTIONS_PER_PAGE = 15;

    private const BRANCHES_PER_PAGE = 10;

    /**
     * The loyalty program dashboard.
     *
     * Settings are kept per branch, so a single "earning rate" card for the whole network makes no
     * sense: the super admin sees figures summed across branches with a table comparing each one's
     * settings, and may pick one branch to see the screen as its manager does. Everyone else is
     * tied to their branch as before.
     *
     * The two tables paginate under different names (page and branchPage) so neither moves the
     * other, and carry the branch filter with them so it is not lost while navigating.
     */
    public function index(Request $request): Response
    {
        $actor = Auth::user();
        $isSuper = $actor->roleName?->isSuperAdmin() ?? false;

        $branchId = $isSuper
            ? ($request->filled('branch') ? (int) $request->input('branch') : null)
            : $actor->branchId;

        $config = $branchId !== null ? LoyaltyConfig::forBranch($branchId) : null;

        // The branch list serves two purposes — the picker and the comparison table — so it is read
        // once and passed to whoever needs it.
        $branches = $isSuper
            ? Branch::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
            : new Collection;

        // Tier and points are per branch: the customers' branch accounts are counted.
        $customers = fn () => CustomerBranch::query()
            ->whereHas('customer')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            // A super admin without a chosen branch sees the whole network; anyone else without a
            // branch (which should not happen) sees nothing rather than everything.
            ->when(! $isSuper && $branchId === null, fn ($q) => $q->whereRaw('1 = 0'));

        $tierCounts = $customers()
            ->selectRaw('tier, COUNT(*) as total')
            ->groupBy('tier')
            ->pluck('total', 'tier');

        $tierDistribution = collect(CustomerTierEnum::cases())->map(fn (CustomerTierEnum $tier) => [
            'tier' => $tier->value,
            'label' => $tier->label(),
            'count' => (int) ($tierCounts[$tier->value] ?? 0),
        ])->values();

        // The points total and the customer count in one query instead of two.
        $totals = $customers()
            ->selectRaw('COALESCE(SUM(points_balance), 0) as points, COUNT(*) as customers')
            ->first();

        return Inertia::render('loyalty/index', [
            // Without a chosen branch there is no single set of settings to show — the table below
            // takes its place.
            'config' => $config ? [
                'active' => (bool) $config->is_active,
                'earningRate' => (float) $config->earning_rate,
                'redemptionRate' => (float) $config->redemption_rate,
                'minRedemptionPoints' => (int) $config->min_redemption_points,
                'expiryMonths' => $config->expiry_months,
            ] : null,
            'outstandingPoints' => (int) $totals->points,
            'customerCount' => (int) $totals->customers,
            'tierDistribution' => $tierDistribution,
            'transactions' => $this->transactions($branchId, $isSuper),
            'branchConfigs' => $isSuper && $branchId === null
                ? $this->branchConfigs($request, $branches)
                : ['data' => [], 'meta' => null],
            // The card's counter is computed over the whole network, not the displayed table page.
            'branchSummary' => $isSuper && $branchId === null
                ? ['total' => $branches->count(), 'active' => $this->activeBranchCount($branches)]
                : null,
            'branches' => $branches,
            'isSuperAdmin' => $isSuper,
            'filters' => ['branch' => $branchId !== null ? (string) $branchId : null],
        ]);
    }

    /**
     * The points movement log, paginated.
     *
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
     */
    private function transactions(?int $branchId, bool $isSuper): array
    {
        $paginator = LoyaltyTransaction::query()
            ->with('customer:id,full_name,phone')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when(! $isSuper && $branchId === null, fn ($q) => $q->whereRaw('1 = 0'))
            ->latest('created_at')
            ->paginate(self::TRANSACTIONS_PER_PAGE)
            ->withQueryString();

        return $this->pagedProp($paginator, fn (LoyaltyTransaction $tx) => [
            'id' => $tx->id,
            'customerName' => $tx->customer?->full_name,
            'customerPhone' => $tx->customer?->phone,
            'type' => $tx->type->value,
            'typeLabel' => $tx->type->label(),
            'points' => $tx->points,
            'balanceAfter' => $tx->balance_after,
            'createdAt' => $tx->created_at->format('Y-m-d H:i'),
        ]);
    }

    /**
     * Loyalty settings for each active branch with its standing points — the comparison screen the
     * super admin opens on. A branch with no settings row yet is shown with the defaults (program
     * enabled at its initial rates), not with misleading zeros.
     *
     * The branches are already loaded for the picker, so they are paginated in memory without
     * querying again; settings and points are only requested for the displayed page's branches.
     *
     * @param  Collection<int, Branch>  $branches
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
     */
    private function branchConfigs(Request $request, Collection $branches): array
    {
        $page = max(1, (int) $request->input('branchPage', 1));
        $total = $branches->count();
        $lastPage = max(1, (int) ceil($total / self::BRANCHES_PER_PAGE));
        $page = min($page, $lastPage);

        $pageBranches = $branches->slice(($page - 1) * self::BRANCHES_PER_PAGE, self::BRANCHES_PER_PAGE)->values();
        $ids = $pageBranches->pluck('id');

        $configs = LoyaltyConfig::query()->whereIn('branch_id', $ids)->get()->keyBy('branch_id');

        $points = CustomerBranch::query()
            ->whereHas('customer')
            ->whereIn('branch_id', $ids)
            ->selectRaw('branch_id, SUM(points_balance) as total')
            ->groupBy('branch_id')
            ->pluck('total', 'branch_id');

        $defaults = new LoyaltyConfig;

        return [
            'data' => $pageBranches->map(function (Branch $branch) use ($configs, $points, $defaults) {
                $config = $configs->get($branch->id) ?? $defaults;

                return [
                    'branchId' => $branch->id,
                    'branchName' => $branch->name,
                    'active' => (bool) ($config->is_active ?? true),
                    'earningRate' => (float) ($config->earning_rate ?? 1),
                    'redemptionRate' => (float) ($config->redemption_rate ?? 100),
                    'minRedemptionPoints' => (int) ($config->min_redemption_points ?? 500),
                    'expiryMonths' => $config->expiry_months,
                    'outstandingPoints' => (int) ($points[$branch->id] ?? 0),
                ];
            })->all(),
            'meta' => $this->pageMeta($page, $lastPage, $total, self::BRANCHES_PER_PAGE),
        ];
    }

    /**
     * The number of branches where the loyalty program runs. A branch with no settings row yet runs
     * on the default (enabled), so only those explicitly stopped are subtracted.
     *
     * @param  Collection<int, Branch>  $branches
     */
    private function activeBranchCount(Collection $branches): int
    {
        $disabled = LoyaltyConfig::query()
            ->whereIn('branch_id', $branches->pluck('id'))
            ->where('is_active', false)
            ->count();

        return max(0, $branches->count() - $disabled);
    }
}
