<?php

namespace App\Modules\Catalog\Actions;

use App\Modules\Catalog\Models\Service;
use App\Modules\Catalog\Queries\CatalogLookup;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;

/**
 * Archives a category (US-SVC-04, LAC-09): a soft delete, never reversible by the application in the MVP. A category that still
 * has an active service (not archived and `is_active`) is refused with 409. The row is locked first, and `CreateService` and
 * `UpdateService` lock the same row before they put a service in it, so a service that is being added at the same time is
 * either counted here or refused there.
 */
final class ArchiveServiceCategory
{
    public function __construct(private readonly CatalogLookup $catalog) {}

    /** @throws ProblemException 404, 409 `service_category_archived` or `service_category_has_active_services` */
    public function handle(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $category = $this->catalog->lockActiveCategory($id);

            if (Service::query()->where('category_id', $category->getKey())->where('is_active', true)->exists()) {
                throw new ProblemException('service_category_has_active_services');
            }

            $category->delete();
        });
    }
}
