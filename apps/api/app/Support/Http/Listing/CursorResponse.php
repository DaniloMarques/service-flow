<?php

namespace App\Support\Http\Listing;

use Closure;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

/**
 * Keyset pagination for the lists that only grow (timeline, comments, board columns): `data` and `meta` (limit, has_more,
 * next_cursor, prev_cursor), no total, no offset. It is stable under inserts: the next page continues after the last item
 * served, whatever was created meanwhile.
 *
 * The order is a list of columns with a direction and must end with a unique column (the `id`). Directions may differ
 * between columns, so a list ordered by priority weight descending and number ascending works. The columns must be in
 * the selected row. The cursor only moves forward: `prev_cursor` is always null (the interface "loads more").
 */
final class CursorResponse
{
    /**
     * @param  EloquentBuilder<*>|Builder  $query  scoped to the tenant and the visibility, not yet ordered
     * @param  list<array{0: string, 1: 'asc'|'desc'}>  $order  for example [['occurred_at', 'desc'], ['id', 'desc']]
     * @param  Closure(mixed): array<string, mixed>  $item
     * @param  string  $bind  what else the cursor is bound to besides the order (the company and the column of a board): a cursor
     *                        presented with another binding is a 422, like a forged one
     */
    public static function make(EloquentBuilder|Builder $query, array $order, CursorQuery $page, Closure $item, string $bind = ''): JsonResponse
    {
        $slice = self::slice($query, $order, $page, $bind);

        return response()->json([
            'data' => $slice['rows']->map($item)->all(),
            'meta' => [
                'limit' => $page->limit,
                'has_more' => $slice['has_more'],
                'next_cursor' => $slice['next_cursor'],
                'prev_cursor' => null,
            ],
        ]);
    }

    /**
     * One page of rows and the cursor of the next one, for a caller that builds its own envelope (the columns of the board).
     *
     * @param  EloquentBuilder<*>|Builder  $query
     * @param  list<array{0: string, 1: 'asc'|'desc'}>  $order
     * @return array{rows: Collection<int, mixed>, has_more: bool, next_cursor: string|null}
     */
    public static function slice(EloquentBuilder|Builder $query, array $order, CursorQuery $page, string $bind = ''): array
    {
        $scope = substr(sha1(json_encode([$order, $bind], JSON_THROW_ON_ERROR)), 0, 12);

        if ($page->cursor !== null) {
            self::after($query, $order, Cursor::decode($page->cursor, $scope));
        }

        foreach ($order as [$column, $direction]) {
            $query->orderBy($column, $direction);
        }

        $rows = $query->limit($page->limit + 1)->get();
        $hasMore = $rows->count() > $page->limit;
        $rows = $rows->take($page->limit)->values();

        $last = $rows->last();

        return [
            'rows' => $rows,
            'has_more' => $hasMore,
            'next_cursor' => $hasMore && $last !== null ? Cursor::encode(array_map(fn (array $part): mixed => self::valueOf($last, $part[0]), $order), $scope) : null,
        ];
    }

    /**
     * Rows strictly after the cursor: (c0 > v0) or (c0 = v0 and c1 > v1) or ..., each comparison by its own direction.
     *
     * @param  EloquentBuilder<*>|Builder  $query
     * @param  list<array{0: string, 1: 'asc'|'desc'}>  $order
     * @param  list<scalar|null>  $values
     */
    private static function after(EloquentBuilder|Builder $query, array $order, array $values): void
    {
        if (count($values) !== count($order)) {
            Cursor::decode('invalid', 'invalid');
        }

        $query->where(function ($group) use ($order, $values): void {
            foreach ($order as $i => [$column, $direction]) {
                $group->orWhere(function ($branch) use ($order, $values, $i, $column, $direction): void {
                    for ($j = 0; $j < $i; $j++) {
                        $branch->where($order[$j][0], '=', $values[$j]);
                    }
                    $branch->where($column, $direction === 'asc' ? '>' : '<', $values[$i]);
                });
            }
        });
    }

    private static function valueOf(mixed $row, string $column): mixed
    {
        // A column may be qualified by its table (`work_orders.id`) when the query joins others: the row has it without the table
        $attribute = str_contains($column, '.') ? substr($column, strrpos($column, '.') + 1) : $column;

        // The raw value keeps the microseconds of a timestamp, which a cast to Carbon would also keep but format differently
        return $row instanceof Model ? $row->getRawOriginal($attribute) : $row->{$attribute};
    }
}
