<?php

namespace App\Modules\Catalog\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Catalog\Models\Service;
use App\Modules\Catalog\Models\ServiceCategory;
use App\Modules\Catalog\Queries\CatalogLookup;
use App\Modules\Catalog\Support\CatalogFields;
use App\Modules\Catalog\Support\ServiceAudit;
use App\Support\Http\ProblemException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Edits, inactivates or reactivates a service (US-SVC-02, US-SVC-03, BR-SVC-03, BR-SVC-05). An archived service is not editable
 * (409 `service_archived`, no restoration in the MVP). Changing the duration or the price changes no order that exists (an order
 * copies them at creation). A service cannot be moved into an archived category (422), nor reactivated inside one (409).
 */
final class UpdateService
{
    public function __construct(private readonly CatalogLookup $catalog, private readonly RecordAuditEvent $audit) {}

    /**
     * @param  array<string, mixed>  $data  the validated body (only the fields that were sent)
     *
     * @throws ProblemException 403 `field_forbidden`, 404, 409 `service_archived`, `service_name_taken` or `service_category_archived`
     * @throws ValidationException `category_id` invalid_reference
     */
    public function handle(string $id, array $data): Service
    {
        $fields = CatalogFields::service($data);
        if (array_key_exists('reference_price', $fields) && ! Gate::allows('finance.view')) {
            throw new ProblemException('field_forbidden', ['field' => 'reference_price']);
        }

        try {
            DB::transaction(function () use ($id, $data, $fields): void {
                $service = $this->catalog->lockActiveService($id);

                if (isset($fields['name']) && ServiceNames::taken($fields['name'], (string) $service->getKey())) {
                    throw new ProblemException('service_name_taken');
                }

                $movesCategory = isset($data['category_id']) && $data['category_id'] !== $service->category_id;
                $reactivates = ($fields['is_active'] ?? false) === true && ! $service->is_active;
                if ($movesCategory || $reactivates) {
                    $category = ServiceCategory::withTrashed()->whereKey($movesCategory ? $data['category_id'] : $service->category_id)->sharedLock()->first();
                    if ($category === null || ($movesCategory && $category->trashed())) {
                        throw ValidationException::withMessages(['category_id' => ['invalid_reference']]);
                    }
                    if ($category->trashed()) {
                        throw new ProblemException('service_category_archived');
                    }
                    if ($movesCategory) {
                        $fields['category_id'] = $category->getKey();
                    }
                }

                $before = ServiceAudit::snapshot($service->getAttributes());
                $service->fill($fields);
                $diff = ServiceAudit::diff($before, ServiceAudit::snapshot($service->getAttributes()));
                if ($diff['changes'] === [] && $diff['restricted'] === []) {
                    return;
                }

                $service->save();
                $this->audit->handle('service.updated', (string) $service->getKey(), $diff['changes'], $diff['restricted']);
            });
        } catch (UniqueConstraintViolationException) {
            throw new ProblemException('service_name_taken');
        }

        return $this->catalog->service($id);
    }
}
