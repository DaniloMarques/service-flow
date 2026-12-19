<?php

namespace App\Modules\Tenancy\Concerns;

use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantScope;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Scopes a model to the current tenant and fills company_id on creation (multi-tenancy.md 3.2).
 * company_id is never mass assignable (BR-SEC-01).
 *
 * @mixin Model
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (Model $model): void {
            $current = app(TenantContext::class)->id();
            $assigned = $model->getAttribute('company_id');

            if ($assigned !== null && $assigned !== $current) {
                throw new LogicException('company_id differs from the tenant context.');
            }

            $model->setAttribute('company_id', $current);
        });
    }
}
