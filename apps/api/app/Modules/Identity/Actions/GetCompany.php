<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Tenancy\Models\Company;
use App\Modules\Tenancy\TenantContext;

/** The company of the session (BR-TEN-02): the only company a request can read, never one the client names. */
final class GetCompany
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function handle(): Company
    {
        return Company::query()->findOrFail($this->tenant->id());
    }
}
