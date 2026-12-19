<?php

namespace App\Modules\Files\Storage;

/** What HEAD says about a stored object. */
final readonly class ObjectHead
{
    public function __construct(public int $size, public string $contentType) {}
}
