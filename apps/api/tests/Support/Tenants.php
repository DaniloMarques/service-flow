<?php

namespace Tests\Support;

use App\Modules\Identity\Actions\RegisterCompany;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Str;

final class Tenants
{
    /**
     * Creates a company with its owner through the real signup action. The tenant context is cleared afterwards.
     */
    public static function create(string $name = 'Empresa Teste'): Tenant
    {
        $slug = Str::lower(Str::random(8));
        $email = "owner.$slug@example.test";

        $company = app(RegisterCompany::class)->handle(
            ['name' => $name],
            ['name' => "Owner $slug", 'email' => $email, 'password' => 'fictitious-password-123'],
        );
        $owner = User::query()->where('email', $email)->firstOrFail();
        app(TenantContext::class)->clear();

        return new Tenant($company, $owner);
    }
}
