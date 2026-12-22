<?php

namespace App\Modules\Customers\Http\Requests;

use App\Support\Http\AsPatch;

class UpdateContactRequest extends CreateContactRequest
{
    use AsPatch;
}
