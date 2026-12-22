<?php

namespace App\Modules\Customers\Http\Requests;

use App\Support\Http\ApiRequest;

/** Query of `DELETE /customers/{id}/contacts/{contact_id}`: the contact that becomes primary when the primary one is removed. */
class DeleteContactRequest extends ApiRequest
{
    /** The one request of a write route that reads its query, and nothing else (a body is a 422 `field_not_allowed`). @return array<string, mixed> */
    public function validationData(): array
    {
        return $this->query();
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return ['new_primary_contact_id' => ['sometimes', 'nullable', 'uuid']];
    }
}
