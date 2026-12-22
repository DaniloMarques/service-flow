<?php

namespace App\Modules\Customers\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A person to talk to at the customer (data-model.md 7.11, BR-CUS-07). One active contact at most is the primary one (partial
 * unique index); removing a contact archives it, because an order may point at it.
 *
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class CustomerContact extends Model
{
    use BelongsToTenant, HasUuids, SoftDeletes;

    protected $fillable = ['customer_id', 'name', 'role_title', 'email', 'phone', 'is_primary'];

    protected function casts(): array
    {
        return ['is_primary' => 'boolean'];
    }
}
