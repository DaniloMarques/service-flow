<?php

namespace App\Modules\Files\Storage;

/** What HEAD says about a stored object. The ETag has no quotes: it changes whenever the bytes of the object are written again. */
final readonly class ObjectHead
{
    public function __construct(public int $size, public string $contentType, public string $etag = '') {}
}
