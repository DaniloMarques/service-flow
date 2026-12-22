<?php

namespace App\Modules\Tenancy\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneIdempotencyKeys extends Command
{
    protected $signature = 'idempotency:prune';

    protected $description = 'Delete the Idempotency-Key rows that expired (every company, through the maintenance function)';

    public function handle(): int
    {
        $removed = (int) DB::selectOne('select prune_expired_idempotency_keys() as removed')->removed;
        $this->info("Pruned $removed expired idempotency keys.");

        return self::SUCCESS;
    }
}
