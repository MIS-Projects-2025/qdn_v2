<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;

/**
 * Shared sort / search / date-range handling for the server-side
 * (paginated) list pages: Compliance Detail, Corrective Action Tracker,
 * Effectiveness Verification, Legacy QDN Records and the TELFORD Calendar.
 *
 * Every page sends the same query string, which the frontend's
 * Components/ListControls.jsx (useServerList / SortableTh) builds:
 *   ?q=...                 free-text search
 *   ?sort=<key>&direction=asc|desc
 *   ?date_from=YYYY-MM-DD&date_to=YYYY-MM-DD
 *
 * Sort keys are always looked up in a whitelist ($sortable: key => column),
 * so a crafted ?sort= can never reach orderBy() as a raw column name.
 */
class ListQuery
{
    /**
     * Apply ?sort / ?direction. $sortable maps the public key the page sends
     * to the real column (e.g. ['verified_at' => 'qa_verified_at']); a plain
     * list ['qdn_no', 'lot_id'] means key = column. Returns the sort actually
     * used, so the page can highlight the right heading.
     *
     * @return array{sort: string, direction: string}
     */
    public static function sort(
        EloquentBuilder|QueryBuilder $query,
        Request $request,
        array $sortable,
        string $defaultSort,
        string $defaultDirection = 'desc',
    ): array {
        $map = array_is_list($sortable) ? array_combine($sortable, $sortable) : $sortable;

        $requested = (string) $request->query('sort', '');
        $sort = array_key_exists($requested, $map) ? $requested : $defaultSort;

        $direction = strtolower((string) $request->query('direction', ''));
        if (!in_array($direction, ['asc', 'desc'], true)) {
            $direction = $sort === $defaultSort ? $defaultDirection : 'asc';
        }

        $query->orderBy($map[$sort] ?? $sort, $direction);

        return ['sort' => $sort, 'direction' => $direction];
    }

    /**
     * Apply ?q to every column in $columns with LIKE %term% (OR-ed together).
     * Returns the trimmed term ('' when none).
     */
    public static function search(EloquentBuilder|QueryBuilder $query, Request $request, array $columns): string
    {
        $term = trim((string) $request->query('q', ''));
        if ($term === '' || $columns === []) {
            return $term;
        }

        $like = '%' . addcslashes($term, '%_\\') . '%';
        $query->where(function ($w) use ($columns, $like) {
            foreach ($columns as $column) {
                $w->orWhere($column, 'like', $like);
            }
        });

        return $term;
    }

    /**
     * Apply ?date_from / ?date_to (inclusive, whole days) to $column.
     * Unparseable dates are ignored instead of throwing.
     */
    public static function dateRange(EloquentBuilder|QueryBuilder $query, Request $request, string $column): void
    {
        if ($from = self::date($request->query('date_from'))) {
            $query->where($column, '>=', $from->startOfDay());
        }
        if ($to = self::date($request->query('date_to'))) {
            $query->where($column, '<=', $to->endOfDay());
        }
    }

    /**
     * Only the query-string keys a list page cares about, without empty
     * values, for the page's `filters` prop.
     */
    public static function filters(Request $request, array $keys, array $sortState = []): array
    {
        $values = array_filter(
            $request->only($keys),
            fn ($v) => $v !== null && $v !== '' && $v !== [],
        );

        return array_merge($values, $sortState);
    }

    private static function date(mixed $value): ?Carbon
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
