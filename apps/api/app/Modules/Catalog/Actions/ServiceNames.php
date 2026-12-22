<?php

namespace App\Modules\Catalog\Actions;

use App\Modules\Catalog\Models\Service;

/** The rule that a service name is unique among the services that are not archived, whatever the case (BR-SVC-02). */
final class ServiceNames
{
    public static function taken(string $name, ?string $exceptId = null): bool
    {
        $query = Service::query()->whereRaw('lower(name) = lower(?)', [$name]);

        return ($exceptId === null ? $query : $query->whereKeyNot($exceptId))->exists();
    }
}
