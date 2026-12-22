<?php

namespace App\Support\Http\Listing;

use Closure;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The envelope of an offset paginated list (conventions.md 3.1 and 4): `data`, `meta` (page, per_page, total, last_page,
 * from, to) and `links` (first, last, prev, next as relative paths that keep the filters). The query is already scoped to the
 * tenant and to the visibility of the user by the query object that built it, and ordered with the `id` tie-break.
 */
final class PagedResponse
{
    /**
     * @param  EloquentBuilder<*>|Builder  $query
     * @param  Closure(mixed): array<string, mixed>  $item  turns one row into its array (usually a Resource)
     * @param  Closure(array<int, mixed>): void|null  $prepare  called once with the rows of the page before they are turned into
     *                                                          arrays, to load whatever the items share in one query instead of one per row
     */
    public static function make(EloquentBuilder|Builder $query, PageQuery $page, Closure $item, Request $request, ?Closure $prepare = null): JsonResponse
    {
        $paginator = $query->paginate($page->perPage, ['*'], 'page', $page->page);

        if ($prepare !== null) {
            $prepare($paginator->items());
        }

        $lastPage = max(1, $paginator->lastPage());
        $items = array_map($item, $paginator->items());

        return response()->json([
            'data' => $items,
            'meta' => [
                'page' => $page->page,
                'per_page' => $page->perPage,
                'total' => $paginator->total(),
                'last_page' => $lastPage,
                'from' => $items === [] ? null : $paginator->firstItem(),
                'to' => $items === [] ? null : $paginator->lastItem(),
            ],
            'links' => [
                'first' => self::link($request, $page->perPage, 1),
                'last' => self::link($request, $page->perPage, $lastPage),
                'prev' => $page->page > 1 ? self::link($request, $page->perPage, min($page->page - 1, $lastPage)) : null,
                'next' => $page->page < $lastPage ? self::link($request, $page->perPage, $page->page + 1) : null,
            ],
        ]);
    }

    private static function link(Request $request, int $perPage, int $page): string
    {
        $query = array_diff_key($request->query(), array_flip(['page', 'per_page']));
        $query = [...$query, 'per_page' => $perPage, 'page' => $page];

        return '/'.$request->path().'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
