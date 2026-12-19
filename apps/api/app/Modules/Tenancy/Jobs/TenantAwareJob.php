<?php

namespace App\Modules\Tenancy\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Base of every job that touches tenant data (BR-TEN-07, multi-tenancy.md 5.1). Requires a valid company id
 * at dispatch time and restores the tenant context around handle(). It deliberately does not use
 * SerializesModels: models would be rehydrated before the context exists, so jobs carry ids only.
 * Laravel 13's Foundation Queueable trait bundles SerializesModels, hence the Bus Queueable trait here.
 */
abstract class TenantAwareJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(public readonly string $companyId)
    {
        if (! Str::isUuid($companyId)) {
            throw new InvalidArgumentException('A tenant job needs a valid company id.');
        }
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [app(RestoreTenantContext::class)];
    }
}
