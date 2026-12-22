<?php

namespace App\Modules\Customers\Http\Requests;

use App\Support\Http\AsPatch;

class UpdateAssetRequest extends CreateAssetRequest
{
    use AsPatch;
}
