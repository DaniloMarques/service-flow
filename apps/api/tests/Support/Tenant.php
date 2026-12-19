<?php

namespace Tests\Support;

use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Tenancy\TenantContext;
use Closure;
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
            // customers does not exist before MVP/5: a customer link only needs some customer_id (no FK yet).
            CompanyUser::query()->create([
                'user_id' => $user->getKey(),
                'role_key' => $role,
                'customer_id' => $role === 'customer' ? (string) Str::uuid7() : null,
            ]);

            return $user;
        });
    }
}
