<?php

namespace App\Modules\Catalog\Actions;

use App\Modules\Catalog\Models\ServiceCategory;
use App\Modules\Catalog\Queries\CatalogLookup;
use App\Modules\Catalog\Support\CatalogFields;
use App\Support\Http\ProblemException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Edits the name, the order or the active flag of a category (US-SVC-01). Inactivating is not archiving, and it does not touch the
 * services of the category. An archived category is not editable (409 `service_category_archived`).
 */
final class UpdateServiceCategory
{
    public function __construct(private readonly CatalogLookup $catalog) {}

    /**
     * @param  array<string, mixed>  $data  the validated body (only the fields that were sent)
     *
     * @throws ProblemException 404, 409 `service_category_name_taken` or `service_category_archived`
     */
    public function handle(string $id, array $data): ServiceCategory
    {
        $fields = CatalogFields::category($data);

        try {
            return DB::transaction(function () use ($id, $fields): ServiceCategory {
                $category = $this->catalog->lockActiveCategory($id);

                if (isset($fields['name']) && ServiceCategory::query()->whereKeyNot($category->getKey())->whereRaw('lower(name) = lower(?)', [$fields['name']])->exists()) {
                    throw new ProblemException('service_category_name_taken');
                }

                $category->fill($fields)->save();

                return $category->refresh();
            });
        } catch (UniqueConstraintViolationException) {
            throw new ProblemException('service_category_name_taken');
        }
    }
}
