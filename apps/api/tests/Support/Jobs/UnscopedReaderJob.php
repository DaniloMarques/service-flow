<?php

namespace Tests\Support\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Sql;

/** A job without tenant handling that reads a tenant table with raw SQL: it must see nothing. */
class UnscopedReaderJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    /** @var list<array<string, mixed>> */
    public static array $log = [];

    public function handle(): void
    {
        static::$log[] = ['session' => Sql::session()['company'], 'roles_visible' => DB::table('roles')->count()];
    }
}
