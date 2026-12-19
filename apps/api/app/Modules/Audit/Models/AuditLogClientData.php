<?php

namespace App\Modules\Audit\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * IP and user agent of an audit event, purged after 90 days by sf_maintenance.
 */
class AuditLogClientData extends Model
{
    use BelongsToTenant;

    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'audit_log_client_data';

    protected $primaryKey = 'audit_log_id';

    protected $keyType = 'string';

    protected $fillable = ['audit_log_id', 'ip', 'user_agent'];
}
