<?php

namespace Tests\Support;

use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A fictitious company created through the real signup action, plus helpers to act inside it.
 */
final class Tenant
{
    /** @var array<string, User> */
    public array $members = [];

    public function __construct(public readonly Company $company, public readonly User $owner)
    {
        $this->members['owner'] = $owner;
    }

    public function id(): string
    {
        return $this->company->getKey();
    }

    /**
     * Runs the callback as the owner of the company, with the tenant context set.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(Closure $callback): mixed
    {
        return app(TenantContext::class)->run($this->id(), $callback, $this->owner->getKey(), 'owner');
    }

    /**
     * Adds a member with the given role (one of the five seeded roles).
     */
    public function addMember(string $role): User
    {
        return $this->members[$role] ??= $this->run(function () use ($role): User {
            $user = User::factory()->create();
            // A portal link points at a customer of the company (foreign key of the customers migration).
            CompanyUser::query()->create([
                'user_id' => $user->getKey(),
                'role_key' => $role,
                'customer_id' => $role === 'customer' ? $this->makeCustomer() : null,
            ]);

            return $user;
        });
    }

    /** A minimal customer of the company, made as its owner; the id. */
    private function makeCustomer(): string
    {
        $id = (string) Str::uuid7();
        DB::insert("insert into customers (id, company_id, type, name, email, created_by) values (?, ?, 'company', 'Cliente do portal', 'portal@example.test', ?)", [$id, $this->id(), $this->owner->getKey()]);

        return $id;
    }
}
