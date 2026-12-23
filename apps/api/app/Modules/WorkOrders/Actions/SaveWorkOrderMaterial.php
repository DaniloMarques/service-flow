<?php

namespace App\Modules\WorkOrders\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Tenancy\TenantContext;
use App\Modules\WorkOrders\Models\WorkOrderMaterial;
use App\Modules\WorkOrders\Queries\WorkOrderMaterials;
use App\Modules\WorkOrders\Support\MaterialAudit;
use App\Modules\WorkOrders\Support\OrderLocks;
use App\Modules\WorkOrders\Support\StateGuard;
use App\Modules\WorkOrders\Support\WorkOrderStatuses;
use App\Support\Http\ProblemException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Registers, edits and removes the materials of an order (US-WO-31, BR-WO-44): a plain record, no stock. The order is locked while the row
 * is written; `closed` and `cancelled` are `work_order_locked`, and so are `open`, `assigned` and `scheduled` for the materials only
 * (`action_not_allowed_in_status`): the work has not started. The cost is financial (BR-PER-07): a user without `finance.view` who sends `unit_cost`
 * is a 403 `field_forbidden` (on an edit, even `null`), and the line cost is the database's own `round(quantity * unit_cost, 2)`, never an input
 * (BR-SEC-09). A product above 9,999,999,999.99 is a 422 on `unit_cost` before the database could overflow. The first cost ever written
 * locks the currency of the company (BR-TEN-13). The events keep the cost only in `restricted_changes`.
 */
final class SaveWorkOrderMaterial
{
    /** The largest line cost: numeric(12,2) leaves ten digits before the point. */
    private const CEILING = '9999999999.99';

    public function __construct(
        private readonly OrderLocks $locks,
        private readonly StateGuard $guard,
        private readonly RecordAuditEvent $audit,
        private readonly PermissionChecker $permissions,
        private readonly WorkOrderMaterials $materials,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * @param  array<string, mixed>  $data  the validated body
     *
     * @throws ProblemException 403 `field_forbidden`, 404, 409
     * @throws ValidationException 422
     */
    public function create(User $actor, string $workOrderId, array $data): WorkOrderMaterial
    {
        $this->costAllowed($actor, ($data['unit_cost'] ?? null) !== null);

        $id = DB::transaction(function () use ($actor, $workOrderId, $data): string {
            $order = $this->locks->lock($workOrderId, $actor);
            $this->guard->inStatus($order, $actor, 'register_material', WorkOrderStatuses::MATERIALS, null);

            $values = $this->values($data, []);
            $material = WorkOrderMaterial::query()->forceCreate([...$values, 'work_order_id' => $order->getKey(), 'created_by' => $actor->getKey()]);
            $this->lockCurrency($values['unit_cost']);

            [$changes, $restricted] = MaterialAudit::diff([], $this->materials->snapshot((string) $material->getKey()));
            $this->audit->handle('work_order.material_added', (string) $order->getKey(), $changes, $restricted);

            return (string) $material->getKey();
        });

        return $this->materials->one($id);
    }

    /**
     * @param  array<string, mixed>  $data  the validated body, only the fields to change
     *
     * @throws ProblemException 403, 404, 409
     * @throws ValidationException 422
     */
    public function edit(User $actor, string $workOrderId, string $materialId, array $data): WorkOrderMaterial
    {
        $this->costAllowed($actor, array_key_exists('unit_cost', $data));

        DB::transaction(function () use ($actor, $workOrderId, $materialId, $data): void {
            $order = $this->locks->lock($workOrderId, $actor);
            $this->guard->inStatus($order, $actor, 'register_material', WorkOrderStatuses::MATERIALS, null);

            $material = $this->materials->lock((string) $order->getKey(), $materialId);
            $before = $this->materials->snapshot($materialId);
            $values = $this->values($data, $before);

            $material->forceFill([...$values, 'updated_at' => CarbonImmutable::now()])->save();
            $this->lockCurrency($values['unit_cost']);

            [$changes, $restricted] = MaterialAudit::diff($before, $this->materials->snapshot($materialId));
            if ($changes !== [] || $restricted !== []) {
                $this->audit->handle('work_order.material_updated', (string) $order->getKey(), $changes, $restricted);
            }
        });

        return $this->materials->one($materialId);
    }

    /** @throws ProblemException 404, 409 */
    public function remove(User $actor, string $workOrderId, string $materialId): void
    {
        DB::transaction(function () use ($actor, $workOrderId, $materialId): void {
            $order = $this->locks->lock($workOrderId, $actor);
            $this->guard->inStatus($order, $actor, 'register_material', WorkOrderStatuses::MATERIALS, null);

            $material = $this->materials->lock((string) $order->getKey(), $materialId);
            $before = $this->materials->snapshot($materialId);

            $material->forceFill(['deleted_at' => CarbonImmutable::now(), 'updated_at' => CarbonImmutable::now()])->save();

            // The snapshot of what was removed: the plain fields in `changes`, the cost in `restricted_changes` (data-model.md 7.23)
            [$changes, $restricted] = MaterialAudit::diff($before, []);
            $this->audit->handle('work_order.material_removed', (string) $order->getKey(), $changes, $restricted);
        });
    }

    /** @throws ProblemException 403 `field_forbidden` */
    private function costAllowed(User $actor, bool $sendsCost): void
    {
        if ($sendsCost && ! $this->permissions->allows($actor, 'finance.view')) {
            throw new ProblemException('field_forbidden', ['field' => 'unit_cost']);
        }
    }

    /**
     * The row to write: what the body sends over what the material already has. The checks of the numbers are here, after the state of the order.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string|null>  $current  description, quantity, unit and unit_cost the material has now (empty for a new one)
     * @return array{description: string, quantity: string, unit: string|null, unit_cost: string|null}
     *
     * @throws ValidationException
     */
    private function values(array $data, array $current): array
    {
        $values = [
            'description' => trim((string) (array_key_exists('description', $data) ? $data['description'] : ($current['description'] ?? ''))),
            'quantity' => (string) (array_key_exists('quantity', $data) ? $data['quantity'] : ($current['quantity'] ?? '0')),
            'unit' => array_key_exists('unit', $data) ? ($data['unit'] === null ? null : trim((string) $data['unit'])) : ($current['unit'] ?? null),
            'unit_cost' => array_key_exists('unit_cost', $data) ? ($data['unit_cost'] === null ? null : (string) $data['unit_cost']) : ($current['unit_cost'] ?? null),
        ];

        $errors = [];
        if ($values['description'] === '') {
            $errors['description'] = ['required'];
        }
        if ($values['unit'] === '') {
            $values['unit'] = null;
        }
        if (bccomp($values['quantity'], '0', 3) <= 0) {
            $errors['quantity'] = ['out_of_range'];
        }
        if ($values['unit_cost'] !== null && bccomp(bcmul($values['quantity'], $values['unit_cost'], 5), self::CEILING, 5) > 0) {
            // A user who cannot see the cost is not told which of the two numbers is too big: his quantity is what he changed
            $errors[array_key_exists('unit_cost', $data) ? 'unit_cost' : 'quantity'] = ['out_of_range'];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $values;
    }

    /** The first cost ever written fixes the currency of the company (BR-TEN-13). */
    private function lockCurrency(?string $unitCost): void
    {
        if ($unitCost !== null) {
            Company::query()->whereKey($this->tenant->id())->whereNull('currency_locked_at')->update(['currency_locked_at' => CarbonImmutable::now()]);
        }
    }
}
