<?php

namespace Tests;

use App\Modules\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    private static bool $databasePrepared = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (! self::$databasePrepared) {
            $this->prepareDatabase();
            self::$databasePrepared = true;
        }
    }

    protected function tearDown(): void
    {
        // Never let a tenant survive the test, whatever the test did.
        $this->app->make(TenantContext::class)->clear(force: true);

        parent::tearDown();
    }

    /**
     * Builds the schema once per run, as sf_owner (the runtime role cannot do DDL), on the test database only.
     */
    private function prepareDatabase(): void
    {
        $database = (string) config('database.connections.pgsql_owner.database');
        if (! str_ends_with($database, '_test')) {
            throw new RuntimeException("Refusing to rebuild database [$database]: tests must use a *_test database.");
        }

        Artisan::call('migrate:fresh', ['--database' => 'pgsql_owner', '--force' => true]);
    }
}
