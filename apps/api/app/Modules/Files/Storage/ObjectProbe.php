<?php

namespace App\Modules\Files\Storage;

/**
 * What ONE ranged read of an object says: the first bytes, and the ETag, the total size and the content type of the very version
 * that those bytes came from. Read together they cannot belong to two different writes of the object.
 */
final readonly class ObjectProbe
{
    public function __construct(public string $bytes, public string $etag, public int $size, public string $contentType) {}
}
