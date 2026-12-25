<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\BuildsPagedProps;
use App\Http\Resources\Activity\ActivityResource;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Activitylog\Models\Activity;

/**
 * Task 115: the activity log. Two screens over one source (`activity_log`): a general table for all
 * actors, and a timeline for a single user.
 *
 * Nothing is written here — writing already happens through `LogsActivity` on the models and
 * `activity()` in the manual paths. Scope is by actor, not branch: the table has no `branch_id`, so
 * a branch manager reads what their branch's users did.
 */
class ActivityLogController extends Controller
{
    use BuildsPagedProps;

    private const PER_PAGE = 30;

    /** Default range: the last 30 days — the log is read for follow-up, not for one particular day. */
    private const DEFAULT_DAYS = 30;

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', User::class);

        $actor = $request->user();
        $query = $this->scopedQuery($request, $actor);

        if ($request->filled('user')) {
            $query->where('causer_id', (int) $request->input('user'));
        }

        return Inertia::render('activity-log/index', [
            ...$this->sharedProps($request, $query),
            'users' => $this->visibleUsers($actor),
        ]);
    }

    public function forUser(Request $request, User $user): Response
    {
        Gate::authorize('viewActivity', $user);

        $query = $this->scopedQuery($request, $request->user())
            ->where('causer_id', $user->id);

        return Inertia::render('users/activity', [
            'subject' => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'roleLabel' => $user->roleName?->label(),
                'branchName' => $user->workBranch()?->name,
                'isActive' => (bool) $user->is_active,
            ],
            ...$this->sharedProps($request, $query),
        ]);
    }

    /**
     * What the two screens share: the page in display form and the filter state. Ids inside
     * `properties` are translated to names with one query per type present on the page — not per
     * row.
     *
     * @param  Builder<Activity>  $query
     * @return array<string, mixed>
     */
    private function sharedProps(Request $request, Builder $query): array
    {
        $page = $query->paginate(self::PER_PAGE)->withQueryString();
        $names = $this->resolveNames(collect($page->items()));

        return [
            'activities' => $this->pagedProp(
                $page,
                fn (Activity $activity) => (new ActivityResource($activity))->withNames($names)->toArray($request),
            ),
            'logOptions' => $this->logOptions(),
            'filters' => $this->filters($request),
            'defaultFrom' => $this->defaultFrom(),
            'defaultTo' => Carbon::today()->format('Y-m-d'),
        ];
    }

    /**
     * Names of the ids found on one page, grouped by field: `['payment_method_id' => [2 => 'Cash'],
     * …]`. Deleted ones are read too — a log referring to a removed payment method must not lose
     * its name.
     *
     * @param  Collection<int, Activity>  $activities
     * @return array<string, array<int, string>>
     */
    private function resolveNames(Collection $activities): array
    {
        $ids = [];

        foreach ($activities as $activity) {
            $properties = $activity->properties;

            $this->collectIds($properties instanceof Collection ? $properties->all() : (array) $properties, $ids);
        }

        // Many fields point at the same source (`user_id`, `approved_by`, `delivered_by`… are all
        // users), so the query is per source, not per field, or the table would be read twice.
        $groups = [];

        foreach (array_keys($ids) as $field) {
            [$model, $column] = ActivityResource::ID_FIELDS[$field];

            $groups[$model.'|'.$column][] = $field;
        }

        $names = [];

        foreach ($groups as $source => $fields) {
            [$model, $column] = explode('|', $source);

            $map = $model::query()
                ->when(
                    in_array(SoftDeletes::class, class_uses_recursive($model), true),
                    fn ($q) => $q->withTrashed(),
                )
                ->whereKey(array_unique(array_merge(...array_map(fn (string $field) => $ids[$field], $fields))))
                ->pluck($column, 'id')
                ->all();

            foreach ($fields as $field) {
                $names[$field] = $map;
            }
        }

        return $names;
    }

    /**
     * Collects ids from `properties` however nested: `attributes` and `old` together with whatever
     * is on the surface. Collected rather than merged — old and new are two different ids, and
     * folding them into one map used to drop one, leaving a number without a name.
     *
     * @param  array<array-key, mixed>  $properties
     * @param  array<string, list<int>>  $ids
     */
    private function collectIds(array $properties, array &$ids): void
    {
        foreach ($properties as $key => $value) {
            if (is_array($value)) {
                $this->collectIds($value, $ids);

                continue;
            }

            if (is_numeric($value) && isset(ActivityResource::ID_FIELDS[(string) $key])) {
                $ids[(string) $key][] = (int) $value;
            }
        }
    }

    /**
     * The log within the reader's authority and the filter range. A branch manager is limited to
     * their branch's actors and themselves — their own row may not carry a `branch_id` at all (it
     * is read from `branches.owner_id`).
     *
     * @return Builder<Activity>
     */
    private function scopedQuery(Request $request, User $actor): Builder
    {
        $query = Activity::query()
            ->with(['causer:id,name', 'subject'])
            ->latest('id');

        if (! $actor->roleName?->isSuperAdmin()) {
            $branchUsers = User::query()
                ->where('branch_id', $actor->branchId)
                ->select('id');

            $query->where('causer_type', User::class)
                ->where(fn (Builder $q) => $q->whereIn('causer_id', $branchUsers)->orWhere('causer_id', $actor->id));
        }

        $filters = $this->filters($request);

        // A range on the column itself, not whereDate: DATE(created_at) disables the created_at
        // index.
        $query->where('created_at', '>=', $filters['from'])
            ->where('created_at', '<=', $filters['to'].' 23:59:59');

        if ($filters['log'] !== 'all') {
            // Two different names may carry the same label (`customer` and `customers`), so filter
            // by label rather than name, or half the section would disappear.
            $label = ActivityResource::LOG_LABELS[$filters['log']] ?? null;

            $query->whereIn('log_name', $label
                ? array_keys(ActivityResource::LOG_LABELS, $label, true)
                : [$filters['log']]);
        }

        if ($filters['search'] !== '') {
            $search = '%'.$filters['search'].'%';

            $query->where(fn (Builder $q) => $q
                ->where('description', 'like', $search)
                ->orWhereIn('causer_id', User::query()->where('name', 'like', $search)->select('id')));
        }

        return $query;
    }

    /** @return array{from: string, to: string, log: string, search: string, user: string} */
    private function filters(Request $request): array
    {
        return [
            'from' => $request->filled('from') ? (string) $request->input('from') : $this->defaultFrom(),
            'to' => $request->filled('to') ? (string) $request->input('to') : Carbon::today()->format('Y-m-d'),
            'log' => (string) $request->input('log', 'all'),
            'search' => trim((string) $request->input('search', '')),
            'user' => (string) $request->input('user', 'all'),
        ];
    }

    private function defaultFrom(): string
    {
        return Carbon::today()->subDays(self::DEFAULT_DAYS - 1)->format('Y-m-d');
    }

    /**
     * The sections actually present in the table — `log_name` is indexed, so the query is cheap.
     *
     * @return list<array{value: string, label: string}>
     */
    private function logOptions(): array
    {
        return Activity::query()
            ->select('log_name')
            ->whereNotNull('log_name')
            ->distinct()
            ->orderBy('log_name')
            ->pluck('log_name')
            ->map(fn (string $name) => [
                'value' => $name,
                'label' => ActivityResource::LOG_LABELS[$name] ?? $name,
            ])
            ->unique('label')
            ->values()
            ->all();
    }

    /** @return list<array{value: string, label: string}> */
    private function visibleUsers(User $actor): array
    {
        return User::query()
            ->when(! $actor->roleName?->isSuperAdmin(), fn ($q) => $q->where('branch_id', $actor->branchId))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (User $user) => ['value' => (string) $user->id, 'label' => $user->name])
            ->all();
    }
}
