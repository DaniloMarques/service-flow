<?php

namespace App\Modules\WorkOrders\Jobs;

use App\Modules\Files\Jobs\VerifyAttachment;
use App\Modules\Files\Storage\ObjectStore;
use App\Modules\Files\Storage\StorageKey;
use App\Modules\Tenancy\Jobs\TenantAwareJob;
use App\Modules\WorkOrders\Models\WorkOrderAttachment;
use App\Support\Queue\UsesQueueProfile;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Queue `files`: the cleanup of the attachments of ONE company (BR-WO-42, data-model.md 5.3 step 5), always inside its tenant context, so the tenant
 * scope and row level security decide which rows exist and `StorageKey` decides which objects may be touched (the prefix of this company only). The
 * job carries the id of the company and nothing else. It is idempotent and a second run finds nothing left to do: every step is conditional on the
 * state it looks for, and deleting an object that is already gone is not an error.
 *
 *  1. An attachment that was never confirmed after 24 hours: the row is deleted (the only row the database lets go of) and then its object.
 *  2. A removed attachment whose object may still be in the bucket (the call failed at the removal): the object is deleted and the row says so.
 *  3. A confirmed attachment still `pending` after an hour (the verification was lost): the verification is queued again. It decides, so an object that is
 *     not there becomes `rejected` (the row without an object).
 *  4. An object under the attachments of the company that no live row owns (no row, a removed or a rejected one) and that is older than an hour: deleted
 *     (the object without a row; for instance a file sent with a URL whose row the cleanup already removed, or sent again after a rejection).
 *
 * Each step handles `batch` rows at most, oldest first: a backlog is finished by the next runs, not by one burst of deletes against the storage engine.
 */
class CleanupCompanyAttachments extends TenantAwareJob
{
    use UsesQueueProfile;

    public function __construct(string $companyId)
    {
        parent::__construct($companyId);
        $this->applyQueueProfile();
    }

    public function handle(ObjectStore $store, StorageKey $keys): void
    {
        $now = CarbonImmutable::now();
        $batch = (int) config('serviceflow.files.cleanup.batch');
        $done = ['unconfirmed' => 0, 'removed' => 0, 'requeued' => 0, 'orphans' => 0];

        $done['unconfirmed'] = $this->neverConfirmed($store, $keys, $now->subHours((int) config('serviceflow.files.cleanup.pending_ttl_hours')), $batch);
        $done['removed'] = $this->removedWithObject($store, $keys, $batch);
        $done['requeued'] = $this->stuckVerifying($now->subMinutes((int) config('serviceflow.files.cleanup.stuck_minutes')), $batch);
        $done['orphans'] = $this->orphanObjects($store, $keys, $now->subMinutes((int) config('serviceflow.files.cleanup.orphan_grace_minutes')), $batch);

        // Counts only: never a key, a name or an id of an object
        Log::info('files.attachments.cleaned', ['company_id' => $this->companyId, ...$done]);
    }

    private function neverConfirmed(ObjectStore $store, StorageKey $keys, CarbonImmutable $before, int $batch): int
    {
        $removed = 0;
        $rows = WorkOrderAttachment::query()->where('status', 'pending')->whereNull('confirmed_at')->where('created_at', '<', $before)
            ->orderBy('created_at')->limit($batch)->get(['id', 'storage_key']);

        foreach ($rows as $row) {
            // Conditional: a confirmation that arrived while this ran leaves the row alone
            $deleted = WorkOrderAttachment::query()->whereKey($row->getKey())->where('status', 'pending')->whereNull('confirmed_at')->delete();
            if ($deleted === 1) {
                $this->deleteObject($store, $keys, $row->storage_key);
                $removed++;
            }
        }

        return $removed;
    }

    private function removedWithObject(ObjectStore $store, StorageKey $keys, int $batch): int
    {
        $count = 0;
        $rows = WorkOrderAttachment::query()->whereNotNull('deleted_at')->whereNull('object_removed_at')->orderBy('deleted_at')->limit($batch)->get(['id', 'storage_key']);

        foreach ($rows as $row) {
            if ($this->deleteObject($store, $keys, $row->storage_key)) {
                WorkOrderAttachment::query()->whereKey($row->getKey())->update(['object_removed_at' => CarbonImmutable::now()]);
                $count++;
            }
        }

        return $count;
    }

    private function stuckVerifying(CarbonImmutable $before, int $batch): int
    {
        $ids = WorkOrderAttachment::query()->where('status', 'pending')->whereNotNull('confirmed_at')->whereNull('deleted_at')->where('confirmed_at', '<', $before)
            ->orderBy('confirmed_at')->limit($batch)->pluck('id');

        foreach ($ids as $id) {
            dispatch(new VerifyAttachment($this->companyId, (string) $id));
        }

        return $ids->count();
    }

    private function orphanObjects(ObjectStore $store, StorageKey $keys, CarbonImmutable $before, int $batch): int
    {
        $removed = 0;
        $window = [];

        foreach ($store->objectsUnder($keys->attachmentsPrefix()) as $object) {
            // Only what looks like an attachment key of this company, and old enough that no upload can still be in flight for a row that is about to exist
            if ($object['modified'] >= $before || ! $keys->owns($object['key']) || ! Str::isUuid(basename($object['key']))) {
                continue;
            }
            $window[] = $object['key'];
            if (count($window) >= 100) {
                $removed += $this->sweep($store, $keys, $window);
                $window = [];
            }
            if ($removed >= $batch) {
                return $removed;
            }
        }

        return $removed + $this->sweep($store, $keys, $window);
    }

    /**
     * Deletes, among these keys, the ones that no live row owns: a pending or an available row owns its object, anything else does not.
     *
     * @param  list<string>  $candidates
     */
    private function sweep(ObjectStore $store, StorageKey $keys, array $candidates): int
    {
        if ($candidates === []) {
            return 0;
        }

        $alive = WorkOrderAttachment::query()->whereIn('storage_key', $candidates)->whereNull('deleted_at')->whereIn('status', ['pending', 'available'])->pluck('storage_key')->all();
        $removed = 0;
        foreach (array_diff($candidates, $alive) as $key) {
            if ($this->deleteObject($store, $keys, $key)) {
                $removed++;
            }
        }

        return $removed;
    }

    /** True when the object is gone (it did not exist, or was deleted); false when the storage failed, to be tried again by the next run. */
    private function deleteObject(ObjectStore $store, StorageKey $keys, string $key): bool
    {
        try {
            $keys->assertOwned($key);
            $store->delete($key);

            return true;
        } catch (Throwable $e) {
            Log::warning('files.attachments.cleanup_failed', ['company_id' => $this->companyId, 'exception' => $e::class]);

            return false;
        }
    }

    protected function profileQueue(): string
    {
        return 'files';
    }
}
