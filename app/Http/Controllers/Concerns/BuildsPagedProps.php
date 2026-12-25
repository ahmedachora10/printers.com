<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * One shape for paginated tables passed to Inertia pages: `{ data, meta }`.
 *
 * A single page may hold more than one table, each with its own page name (page, invoicePage, …) so
 * navigating one does not send another back to its start. Some do not rest on a database paginator
 * at all — such as a table sliced in memory — so they build their own data and borrow `pageMeta()`
 * alone, letting the other side read one shape whatever the source.
 */
trait BuildsPagedProps
{
    /**
     * @param  LengthAwarePaginator<int, mixed>  $paginator
     * @param  (callable(mixed): array<string, mixed>)|null  $map  Converts each row to its display shape
     * @return array{data: list<mixed>, meta: array<string, int|null>}
     */
    protected function pagedProp(LengthAwarePaginator $paginator, ?callable $map = null): array
    {
        $items = collect($paginator->items());

        return [
            'data' => ($map ? $items->map($map) : $items)->values()->all(),
            'meta' => $this->pageMeta(
                $paginator->currentPage(),
                $paginator->lastPage(),
                $paginator->total(),
                $paginator->perPage(),
            ),
        ];
    }

    /**
     * Task 78: `from` and `to` are part of the header rather than a guess in the UI — the "showing
     * x–y of z" line used to recompute them with an assumed page size and lied on every screen not
     * paginating by it. An empty page returns null, not zero.
     *
     * @return array<string, int|null>
     */
    protected function pageMeta(int $currentPage, int $lastPage, int $total, int $perPage): array
    {
        $from = $total === 0 ? null : ($currentPage - 1) * $perPage + 1;

        return [
            'current_page' => $currentPage,
            'last_page' => $lastPage,
            'total' => $total,
            'per_page' => $perPage,
            'from' => $from,
            'to' => $from === null ? null : min($currentPage * $perPage, $total),
        ];
    }
}
