<?php

namespace App\Modules\Catalog\Http\Requests;

use App\Support\Http\AsPatch;

/** The body of `PATCH /services/{id}`: the same fields, all optional, at least one. */
class UpdateServiceRequest extends CreateServiceRequest
{
    use AsPatch;
}
