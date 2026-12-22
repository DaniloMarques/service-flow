<?php

namespace App\Modules\Catalog\Http\Requests;

use App\Support\Http\AsPatch;

/** The body of `PATCH /service-categories/{id}`: the same fields, all optional, at least one. */
class UpdateServiceCategoryRequest extends CreateServiceCategoryRequest
{
    use AsPatch;
}
