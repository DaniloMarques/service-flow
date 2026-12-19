<?php

namespace App\Modules\Tenancy\Actions;

use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Atomic per-company counter (data-model.md 5.1). One statement: it creates the row on first
 * use and locks it until the end of the calling transaction, so a rollback gives the number back
 * (no gaps) and concurrent creations of the same company queue up. Call it as late as possible.
 */
final class NextCounterValue
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function __invoke(string $name = 'work_order'): int
    {
        $row = DB::selectOne(
            'INSERT INTO company_counters (company_id, name, last_value) VALUES (?, ?, 1)
             ON CONFLICT (company_id, name)
             DO UPDATE SET last_value = company_counters.last_value + 1, updated_at = now()
             RETURNING last_value',
            [$this->tenant->id(), $name],
        );

        return (int) $row->last_value;
    }
}
