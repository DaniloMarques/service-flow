<?php

namespace App\Modules\Catalog\Queries;

use App\Modules\Catalog\Models\Service;
use App\Support\Http\Listing\PageQuery;
use App\Support\Http\Listing\Sorting;
use Illuminate\Database\Eloquent\Builder;

/**
 * The services of SCR-17 and of the order selector. By default only the active ones that are not archived (BR-SVC-03). The search is a
 * fragment of the name: a company has tens of services (data-model.md 7.15), so the unique index on the lower case name is enough and
 * there is no trigram index.
 */
final class ServiceListing
{
    /**
     * @param  array<string, mixed>  $filters  validated: search, category_id, include_inactive, include_archived
     * @return Builder<Service>
     */
    public function filtered(array $filters, PageQuery $page): Builder
    {
        $query = Service::query()->with('category');

        if (filter_var($filters['include_archived'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->withTrashed();
        }
        if (! filter_var($filters['include_inactive'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->where('services.is_active', true);
        }
        if (isset($filters['category_id'])) {
            $query->where('services.category_id', $filters['category_id']);
        }
        if (isset($filters['search']) && trim((string) $filters['search']) !== '') {
            $query->where('services.name', 'ilike', '%'.addcslashes(trim((string) $filters['search']), '\\%_').'%');
        }

        Sorting::apply($query, $page->sorts, [
            'name' => 'services.name',
            'estimated_duration_minutes' => 'services.estimated_duration_minutes',
            'created_at' => 'services.created_at',
        ], 'services.id');

        return $query;
    }
}
