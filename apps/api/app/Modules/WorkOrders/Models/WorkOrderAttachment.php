<?php

namespace App\Modules\WorkOrders\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An attachment of an order (data-model.md 7.22, 5.3, BR-WO-42, BR-WO-43). Born `pending` with the key of its object (built by
 * `StorageKey`, never from the file name); `confirmed_at` says the browser sent the file; `VerifyAttachment` then makes it `available` (and keeps the
 * ETag of the object it checked, `verified_etag`) or `rejected` with a reason. A removal is `deleted_at`; the only row ever deleted is the one that
 * was never confirmed (the cleanup of 24 hours). The key and the ETag never leave the API.
 *
 * @property string $work_order_id
 * @property string $uploaded_by
 * @property string $original_filename
 * @property string $content_type
 * @property int $declared_size_bytes
 * @property int|null $verified_size_bytes
 * @property string $storage_key
 * @property string $status
 * @property Carbon|null $confirmed_at
 * @property string|null $rejection_reason
 * @property string|null $verified_etag
 * @property string $visibility
 * @property Carbon $created_at
 * @property Carbon|null $deleted_at
 * @property string|null $deleted_by
 * @property Carbon|null $object_removed_at
 */
class WorkOrderAttachment extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = ['work_order_id', 'uploaded_by', 'original_filename', 'content_type', 'declared_size_bytes', 'storage_key', 'visibility'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'confirmed_at' => 'datetime', 'deleted_at' => 'datetime', 'object_removed_at' => 'datetime'];
    }

    /** `uploading` is a pending row the browser has not confirmed; `verifying` is a confirmed one that no job has decided (data-model.md 5.3). */
    public function stage(): string
    {
        return $this->status === 'pending' ? ($this->confirmed_at === null ? 'uploading' : 'verifying') : $this->status;
    }
}
