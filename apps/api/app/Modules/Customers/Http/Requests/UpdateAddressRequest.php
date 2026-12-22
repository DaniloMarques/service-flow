<?php

namespace App\Modules\Customers\Http\Requests;

use App\Support\Http\AsPatch;

class UpdateAddressRequest extends CreateAddressRequest
{
    use AsPatch;
}
