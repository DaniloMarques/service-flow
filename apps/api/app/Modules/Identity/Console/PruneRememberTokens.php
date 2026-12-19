<?php

namespace App\Modules\Identity\Console;

use App\Modules\Identity\Auth\RememberTokens;
use Illuminate\Console\Command;

class PruneRememberTokens extends Command
{
    protected $signature = 'auth:prune-remember-tokens';

    protected $description = 'Delete remembered device tokens that expired more than the grace period ago';

    public function handle(RememberTokens $remembers): int
    {
        $this->info('Pruned '.$remembers->pruneExpired().' expired remember tokens.');

        return self::SUCCESS;
    }
}
