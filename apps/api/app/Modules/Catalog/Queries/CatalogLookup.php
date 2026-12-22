<?php

namespace App\Modules\Catalog\Queries;

use App\Modules\Catalog\Models\Service;
use App\Modules\Catalog\Models\ServiceCategory;
use App\Support\Http\ProblemException;
use Illuminate\Support\Str;

/**
 * Finds a category or a service of the active company (the tenant scope fixes the company, so another company's id is a plain 404,
 * BR-TEN-04). An archived one is still readable (an order keeps showing the name, BR-SVC-04) but cannot be changed (409).
 */
final class CatalogLookup
{
    /** @throws ProblemException 404 when the id is malformed, unknown, or of another company */
    public function category(string $id): ServiceCategory
    {
        return $this->loadCategory($id, lock: false);
    }

    /**
     * Locks the row of an active category (inside a transaction): two changes of the same category, or the archive of a category while a
     * service is being put in it, run one after the other.
     *
     * @throws ProblemException 404, or 409 `service_category_archived`
     */
    public function lockActiveCategory(string $id): ServiceCategory
    {
        $category = $this->loadCategory($id, lock: true);

        return $category->trashed() ? throw new ProblemException('service_category_archived') : $category;
    }

    /** @throws ProblemException 404 */
    public function lockCategory(string $id): ServiceCategory
    {
        return $this->loadCategory($id, lock: true);
    }

    /** @throws ProblemException 404 */
    public function service(string $id): Service
    {
        return $this->loadService($id, lock: false);
    }

    /** @throws ProblemException 404 */
    public function lockService(string $id): Service
    {
        return $this->loadService($id, lock: true);
    }

    /** @throws ProblemException 404, or 409 `service_archived` */
    public function lockActiveService(string $id): Service
    {
        $service = $this->loadService($id, lock: true);

        return $service->trashed() ? throw new ProblemException('service_archived') : $service;
    }

    private function loadCategory(string $id, bool $lock): ServiceCategory
    {
        if (! Str::isUuid($id)) {
            throw new ProblemException('not_found');
        }

        $query = ServiceCategory::withTrashed()->whereKey($id);

        return ($lock ? $query->lockForUpdate() : $query)->first() ?? throw new ProblemException('not_found');
    }

    private function loadService(string $id, bool $lock): Service
    {
        if (! Str::isUuid($id)) {
            throw new ProblemException('not_found');
        }

        $query = Service::withTrashed()->whereKey($id)->with('category');

        return ($lock ? $query->lockForUpdate() : $query)->first() ?? throw new ProblemException('not_found');
    }
}
