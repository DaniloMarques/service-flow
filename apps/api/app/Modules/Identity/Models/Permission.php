<?php

namespace App\Modules\Identity\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Global read-only catalog (data-model.md 7.4). sf_app has SELECT only; the catalog is synced by migration.
 */
class Permission extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'code';

    protected $keyType = 'string';
}
