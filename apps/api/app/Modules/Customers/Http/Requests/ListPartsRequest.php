<?php

namespace App\Modules\Customers\Http\Requests;

use App\Support\Http\Listing\ListRequest;

/** Query of the lists of contacts, addresses and equipment of a customer: only the page (the primary one comes first). */
class ListPartsRequest extends ListRequest
{
    protected function sortableFields(): array
    {
        return ['created_at'];
    }

    protected function defaultSort(): string
    {
        return 'created_at';
    }
}
