<?php

namespace App\Modules\Identity\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use App\Modules\Tenancy\TenantScope;
use Database\Factories\CompanyUserFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Link between a global account and a company; the role lives here (data-model.md 7.3).
 * Composite key (company_id, user_id): rows are written with create() and changed with query updates.
 */
#[UseFactory(CompanyUserFactory::class)]
class CompanyUser extends Model
{
    /** @use HasFactory<CompanyUserFactory> */
    use BelongsToTenant, HasFactory;

    public $incrementing = false;

    protected $table = 'company_user';

    protected $primaryKey = null;

    protected $fillable = ['user_id', 'role_key', 'customer_id', 'status', 'invited_by', 'joined_at'];

    protected function casts(): array
    {
        return ['joined_at' => 'datetime', 'deactivated_at' => 'datetime'];
    }

    /**
     * Links of one account across companies. Only valid before a tenant is active (login, selector):
     * the RLS policy returns just the rows of app.user_id, so the tenant scope is lifted here.
     *
     * @return Builder<CompanyUser>
     */
    public static function ofAccount(string $userId): Builder
    {
        return static::withoutGlobalScope(TenantScope::class)->where('user_id', $userId);
    }
}
