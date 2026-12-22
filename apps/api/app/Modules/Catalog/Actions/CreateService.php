<?php

namespace App\Modules\Catalog\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Catalog\Models\Service;
use App\Modules\Catalog\Models\ServiceCategory;
use App\Modules\Catalog\Support\CatalogFields;
use App\Modules\Catalog\Support\ServiceAudit;
use App\Support\Http\ProblemException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Creates a service (US-SVC-02, BR-SVC-02): the category must be one of the company that is not archived (422 `invalid_reference`,
 * BR-TEN-05), the name is unique among the services that are not archived whatever the case (409). The category row is locked in
 * share mode, so archiving it at the same time either waits for this service (and refuses, because it is active) or comes first (and
 * this is a 422). A reference price needs `finance.view` (403 `field_forbidden`).
 */
final class CreateService
{
    public function __construct(private readonly RecordAuditEvent $audit) {}

    /**
     * @param  array<string, mixed>  $data  the validated body
     *
     * @throws ProblemException 403 `field_forbidden`, 409 `service_name_taken`
     * @throws ValidationException `category_id` invalid_reference
     */
    public function handle(array $data): Service
    {
        $fields = CatalogFields::service($data);
        if (($fields['reference_price'] ?? null) !== null && ! Gate::allows('finance.view')) {
            throw new ProblemException('field_forbidden', ['field' => 'reference_price']);
        }
        if (ServiceNames::taken($fields['name'])) {
            throw new ProblemException('service_name_taken');
        }

        try {
            return DB::transaction(function () use ($data, $fields): Service {
                $category = ServiceCategory::query()->whereKey($data['category_id'])->sharedLock()->first();
                if ($category === null) {
                    throw ValidationException::withMessages(['category_id' => ['invalid_reference']]);
                }

                $service = Service::query()->create([...$fields, 'category_id' => $category->getKey()])->refresh()->load('category');

                $diff = ServiceAudit::diff([], ServiceAudit::snapshot($service->getAttributes()));
                $this->audit->handle('service.created', (string) $service->getKey(), $diff['changes'], $diff['restricted']);

                return $service;
            });
        } catch (UniqueConstraintViolationException) {
            throw new ProblemException('service_name_taken');
        }
    }
}
