<?php

namespace App\Modules\Catalog\Queries;

use App\Modules\Catalog\Models\ServiceCategory;
use App\Support\Http\Listing\PageQuery;
use App\Support\Http\Listing\Sorting;
use Illuminate\Database\Eloquent\Builder;

/** The categories of SCR-17 with the count of their services that are not archived (the side panel asks for `per_page=100`). */
final class ServiceCategoryListing
{
    /**
     * @param  array<string, mixed>  $filters  validated: include_inactive, include_archived
     * @return Builder<ServiceCategory>
     */
    public function filtered(array $filters, PageQuery $page): Builder
    {
        $query = $this->base();

        if (filter_var($filters['include_archived'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->withTrashed();
        }
        if (! filter_var($filters['include_inactive'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->where('service_categories.is_active', true);
        }

        Sorting::apply($query, $page->sorts, [
            'sort_order' => 'service_categories.sort_order',
            'name' => 'service_categories.name',
            'created_at' => 'service_categories.created_at',
        ], 'service_categories.id');

        return $query;
    }

    /** @return Builder<ServiceCategory> */
    public function base(): Builder
    {
        return ServiceCategory::query()->select('service_categories.*')->withCount('services');
    }

    /** One category as the list shows it (with the count). */
    public function one(string $id): ServiceCategory
    {
        return $this->base()->withTrashed()->whereKey($id)->firstOrFail();
    }
}
