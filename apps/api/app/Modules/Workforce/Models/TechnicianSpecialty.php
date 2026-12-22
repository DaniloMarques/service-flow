<?php

namespace App\Modules\Workforce\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One entry of the simple specialty list of a technician (data-model.md 7.16, BR-TEC-02); the list is replaced as a whole. */
class TechnicianSpecialty extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    protected $fillable = ['technician_id', 'name'];
}
