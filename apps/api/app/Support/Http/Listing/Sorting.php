<?php

namespace App\Support\Http\Listing;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;

/**
 * `sort=field` or `sort=-field`, comma separated, over a closed list of fields per operation (conventions.md 5): a field
 * outside the list is a 422, never a column name taken from the client. Ordering is always completed with `id` so that a
 * page neither repeats nor skips an item.
 */
final class Sorting
{
    /**
     * @return list<array{field: string, direction: 'asc'|'desc'}>
     */
    public static function parse(string $sort): array
    {
        $sorts = [];

        foreach (array_filter(explode(',', $sort), fn (string $part): bool => $part !== '') as $part) {
            $sorts[] = str_starts_with($part, '-')
                ? ['field' => substr($part, 1), 'direction' => 'desc']
                : ['field' => $part, 'direction' => 'asc'];
        }

        return $sorts;
    }

    /**
     * @param  list<string>  $allowed
     */
    public static function isValid(string $sort, array $allowed): bool
    {
        $sorts = self::parse($sort);

        if ($sorts === []) {
            return false;
        }

        $fields = array_column($sorts, 'field');

        return array_diff($fields, $allowed) === [] && count($fields) === count(array_unique($fields));
    }

    /**
     * Orders the query by the requested fields, mapped to columns, then by `id` in the direction of the first field.
     *
     * @param  EloquentBuilder<*>|Builder  $query
     * @param  list<array{field: string, direction: 'asc'|'desc'}>  $sorts
     * @param  array<string, string>  $columns  API field => column (or expression); a field not listed is skipped
     */
    public static function apply(EloquentBuilder|Builder $query, array $sorts, array $columns, string $tieBreaker = 'id'): void
    {
        foreach ($sorts as $sort) {
            if (isset($columns[$sort['field']])) {
                $query->orderBy($columns[$sort['field']], $sort['direction']);
            }
        }

        $query->orderBy($tieBreaker, $sorts[0]['direction'] ?? 'asc');
    }
}
