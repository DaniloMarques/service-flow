<?php

namespace App\Modules\Catalog\Actions;

use App\Modules\Catalog\Models\ServiceCategory;
use App\Modules\Catalog\Support\CatalogFields;
use App\Support\Http\ProblemException;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Creates a category (US-SVC-01, BR-SVC-01): the name is unique among the categories that are not archived, whatever the case
 * (`Ar` and `ar` collide). The check comes first so the usual answer is a 409 without touching the index; two requests at the same
 * instant meet the unique index, and its violation is the same 409. The first category audit is not in the catalog of
 * data-model.md 6.3, so none is recorded.
 */
final class CreateServiceCategory
{
    /**
     * @param  array<string, mixed>  $data  the validated body
     *
     * @throws ProblemException 409 `service_category_name_taken`
     */
    public function handle(array $data): ServiceCategory
    {
        $fields = CatalogFields::category($data);

        if (ServiceCategory::query()->whereRaw('lower(name) = lower(?)', [$fields['name']])->exists()) {
            throw new ProblemException('service_category_name_taken');
        }

        try {
            return ServiceCategory::query()->create($fields)->refresh();
        } catch (UniqueConstraintViolationException) {
            throw new ProblemException('service_category_name_taken');
        }
    }
}
