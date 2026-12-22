<?php

namespace App\Modules\Catalog\Http\Resources;

use App\Modules\Catalog\Models\Service;
use App\Modules\Catalog\Models\ServiceCategory;
use App\Support\Http\Instant;

/**
 * The category and the service as the contract writes them (ServiceCategory, Service). `reference_price` is absent, not null, for
 * whoever lacks `finance.view` (BR-SVC-07, US-SVC-05): the Technician and, in the MVP, the Dispatcher.
 */
final class CatalogPresenter
{
    /** @return array<string, mixed> */
    public static function category(ServiceCategory $category): array
    {
        return [
            'id' => (string) $category->getKey(),
            'name' => $category->name,
            'sort_order' => $category->sort_order,
            'is_active' => $category->is_active,
            'services_count' => (int) $category->getAttribute('services_count'),
            'archived_at' => Instant::formatOrNull($category->deleted_at),
            'created_at' => Instant::format($category->created_at),
            'updated_at' => Instant::format($category->updated_at),
        ];
    }

    /**
     * Needs the `category` relation loaded.
     *
     * @return array<string, mixed>
     */
    public static function service(Service $service, bool $withPrice): array
    {
        return [
            'id' => (string) $service->getKey(),
            'category' => ['id' => (string) $service->category_id, 'name' => $service->category->name],
            'name' => $service->name,
            'description' => $service->description,
            'estimated_duration_minutes' => $service->estimated_duration_minutes,
            ...($withPrice ? ['reference_price' => $service->reference_price] : []),
            'instructions' => $service->instructions,
            'is_active' => $service->is_active,
            'archived_at' => Instant::formatOrNull($service->deleted_at),
            'created_at' => Instant::format($service->created_at),
            'updated_at' => Instant::format($service->updated_at),
        ];
    }
}
