<?php

namespace App\Modules\Tenancy\Exceptions;

use RuntimeException;

/**
 * Raised when tenant data is touched without a tenant context: fail closed (multi-tenancy.md 3.1).
 */
final class NoTenantContext extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('No tenant context is set.');
    }
}
