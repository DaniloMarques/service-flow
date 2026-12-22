<?php

namespace App\Modules\Customers\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A piece of equipment of the customer (data-model.md 7.13, BR-CUS-10). The serial number is unique per customer among the
 * active equipment, whatever its case.
 *
 * @property Carbon|null $installed_on
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class CustomerAsset extends Model
{
    use BelongsToTenant, HasUuids, SoftDeletes;

    protected $fillable = ['customer_id', 'asset_type', 'brand', 'model', 'serial_number', 'notes', 'installed_on', 'installation_address_id'];

    protected function casts(): array
    {
        return ['installed_on' => 'date'];
    }
}
