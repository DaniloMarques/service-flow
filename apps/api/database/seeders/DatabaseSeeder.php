<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Production seeds never create tenant data (BR-TEN-15): the permission catalog is a migration.
 * Fictitious companies are created only in local development, by explicit command (make seed).
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('local')) {
            $this->call(DevelopmentSeeder::class);
        }
    }
}
