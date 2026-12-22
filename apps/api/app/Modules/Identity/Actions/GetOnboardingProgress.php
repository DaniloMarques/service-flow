<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\Invitation;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * The progress of the setup checklist, derived from what exists, with no state of its own (UX-02, FLW-01, LAC-02): the company
 * has a phone or an address, the team has an invitation or a second member, there is a service, there is a customer. "Do it
 * later" is not stored. The services and customers tables are read as `DB::table`, not through
 * the models of Catalog and Customers, which Identity does not depend on (ADR-0014).
 */
final class GetOnboardingProgress
{
    public function __construct(private readonly TenantContext $tenant) {}

    /** @return array{completed: bool, steps: list<array{key: string, done: bool}>} */
    public function handle(): array
    {
        $company = Company::query()->findOrFail($this->tenant->id());

        $steps = [
            ['key' => 'company_profile', 'done' => $company->phone !== null || $company->address !== null],
            ['key' => 'team', 'done' => Invitation::query()->exists() || CompanyUser::query()->count() > 1],
            ['key' => 'services', 'done' => $this->anyRow('services')],
            ['key' => 'first_customer', 'done' => $this->anyRow('customers')],
        ];

        return ['completed' => collect($steps)->every(fn (array $step): bool => $step['done']), 'steps' => $steps];
    }

    /** Row level security makes the question about this company only. */
    private function anyRow(string $table): bool
    {
        return DB::table($table)->exists();
    }
}
