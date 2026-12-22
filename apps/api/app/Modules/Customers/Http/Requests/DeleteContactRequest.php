<?php

namespace App\Modules\Customers\Http\Requests;

use App\Support\Http\ApiRequest;

/** Query of `DELETE /customers/{id}/contacts/{contact_id}`: the contact that becomes primary when the primary one is removed. */
class DeleteContactRequest extends ApiRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return ['new_primary_contact_id' => ['sometimes', 'nullable', 'uuid']];
    }
}
