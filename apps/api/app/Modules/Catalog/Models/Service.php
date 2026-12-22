<?php

namespace App\Modules\Catalog\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A service the company sells (data-model.md 7.15, BR-SVC-02). The duration and the reference price are suggestions that an order
 * copies at creation (BR-SVC-05); the price is financial data and leaves the API only for `finance.view` (BR-SVC-07). Archiving is
 * a soft delete, allowed with orders (BR-SVC-04).
 *
 * @property string $category_id
 * @property string $name
 * @property string|null $description
 * @property int $estimated_duration_minutes
 * @property string|null $reference_price decimal with two places, as a string
 * @property string|null $instructions
 * @property bool $is_active
 * @property Carbon|null $deleted_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Service extends Model
{
    use BelongsToTenant, HasUuids, SoftDeletes;

    protected $fillable = ['category_id', 'name', 'description', 'estimated_duration_minutes', 'reference_price', 'instructions', 'is_active'];

    protected function casts(): array
    {
        return ['estimated_duration_minutes' => 'integer', 'is_active' => 'boolean'];
    }

    /** @return BelongsTo<ServiceCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ServiceCategory::class, 'category_id')->withTrashed();
    }
}
