<?php

namespace App\Modules\WorkOrders\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A comment of an order (data-model.md 7.21, BR-WO-40, BR-WO-41): plain text, with author and instant. Append-only in the database (a trigger refuses
 * `UPDATE` and `DELETE`), so there is no edition and no removal in the MVP. The name and the role of the author are read with the row
 * (`author_name`, `author_role_key`) by `WorkOrderComments`.
 *
 * @property string $work_order_id
 * @property string $author_user_id
 * @property string $body
 * @property string $visibility
 * @property Carbon $created_at
 */
class WorkOrderComment extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = ['work_order_id', 'author_user_id', 'body', 'visibility'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}
