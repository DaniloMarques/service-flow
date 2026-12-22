<?php

namespace App\Modules\WorkOrders\Http\Requests;

use App\Support\Http\Listing\ListRequest;

/** Query of `GET /work-orders/{id}/materials` (listWorkOrderMaterials): `page`, `per_page` and `sort` over `created_at` and `description`. */
class ListMaterialsRequest extends ListRequest
{
    protected function sortableFields(): array
    {
        return ['created_at', 'description'];
    }

    protected function defaultSort(): string
    {
        return 'created_at';
    }
}
