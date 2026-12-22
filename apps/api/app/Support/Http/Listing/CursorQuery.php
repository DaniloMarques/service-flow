<?php

namespace App\Support\Http\Listing;

/** The validated size and position of a cursor paginated list. */
final readonly class CursorQuery
{
    public function __construct(
        public int $limit,
        public ?string $cursor,
    ) {}
}
