<?php

namespace App\Modules\Customers\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A service address of the customer (data-model.md 7.12, BR-CUS-08). No snapshot: an order shows the current address.
 *
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class CustomerAddress extends Model
{
    use BelongsToTenant, HasUuids, SoftDeletes;

    protected $fillable = ['customer_id', 'label', 'street', 'number', 'complement', 'district', 'city', 'state', 'postal_code', 'country', 'access_notes', 'is_primary'];

    protected function casts(): array
    {
        return ['is_primary' => 'boolean'];
    }
}
