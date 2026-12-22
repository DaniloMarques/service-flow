<?php

namespace App\Modules\Customers\Http\Requests;

use App\Support\Http\ApiRequest;

/** The body of `POST /customers/search`: the document, in the body so that it never reaches a URL or an access log (BR-CUS-04). */
class SearchByDocumentRequest extends ApiRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return ['document' => ['required', 'string', 'max:20', 'regex:/^[0-9A-Za-z.\/-]*$/']];
    }
}
