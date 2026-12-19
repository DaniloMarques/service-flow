<?php

namespace App\Modules\Tenancy\Models;

use Database\Factories\CompanyFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Root of the tenant (data-model.md 7.1). Protected by RLS (id = tenant), not by a global scope.
 */
#[UseFactory(CompanyFactory::class)]
class Company extends Model
{
    /** @use HasFactory<CompanyFactory> */
    use HasFactory, HasUuids;

    protected $fillable = ['name', 'phone', 'address', 'locale', 'currency_code', 'timezone', 'is_demo'];

    protected function casts(): array
    {
        return ['is_demo' => 'boolean', 'currency_locked_at' => 'datetime', 'closure_requested_at' => 'datetime'];
    }
}
