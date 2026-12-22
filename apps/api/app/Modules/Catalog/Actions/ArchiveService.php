<?php

namespace App\Modules\Catalog\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Catalog\Queries\CatalogLookup;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;

/**
 * Archives a service (US-SVC-04, BR-SVC-04): a soft delete that is allowed even when orders use the service, because an
 * order keeps its reference and keeps showing the name. An archived service behaves as inactive and leaves the selectors. No
 * restoration in the MVP, so a second archive is a 409.
 */
final class ArchiveService
{
    public function __construct(private readonly CatalogLookup $catalog, private readonly RecordAuditEvent $audit) {}

    /** @throws ProblemException 404 or 409 `service_archived` */
    public function handle(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $service = $this->catalog->lockActiveService($id);

            $service->delete();
            $this->audit->handle('service.archived', (string) $service->getKey());
        });
    }
}
