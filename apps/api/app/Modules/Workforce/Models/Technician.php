<?php

namespace App\Modules\Workforce\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * The operational profile of a user with the role Technician (data-model.md 7.16, BR-TEC-01): a phone, a simple list of
 * specialties and an active flag. The name is the user's (`technician_name`, filled by the join of `Technicians`). Archiving is a
 * soft delete and an archived profile is never active.
 *
 * @property string $user_id
 * @property string|null $phone
 * @property bool $is_active
 * @property Carbon|null $deleted_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Technician extends Model
{
    use BelongsToTenant, HasUuids, SoftDeletes;

    protected $fillable = ['user_id', 'phone', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** @return HasMany<TechnicianSpecialty, $this> */
    public function specialties(): HasMany
    {
        // The id is a UUID v7, which grows with time inside one session: the order in which the list was written
        return $this->hasMany(TechnicianSpecialty::class)->orderBy('id');
    }
}
