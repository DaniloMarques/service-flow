<?php

namespace App\Support\Http\Listing;

/** The validated page, size and order of an offset paginated list. */
final readonly class PageQuery
{
    /**
     * @param  list<array{field: string, direction: 'asc'|'desc'}>  $sorts
     */
    public function __construct(
        public int $page,
        public int $perPage,
        public array $sorts,
    ) {}
}
