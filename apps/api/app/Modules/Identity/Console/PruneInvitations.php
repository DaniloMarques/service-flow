<?php

namespace App\Modules\Identity\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneInvitations extends Command
{
    protected $signature = 'invitations:prune';

    protected $description = 'Delete the invitations that expired or were accepted more than 30 days ago (every company, through the maintenance function)';

    public function handle(): int
    {
        $removed = (int) DB::selectOne('select prune_old_invitations() as removed')->removed;
        $this->info("Pruned $removed old invitations.");

        return self::SUCCESS;
    }
}
