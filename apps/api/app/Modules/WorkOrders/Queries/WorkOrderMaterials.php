<?php

namespace App\Modules\WorkOrders\Queries;

use App\Modules\Identity\Models\User;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Modules\WorkOrders\Models\WorkOrderMaterial;
use App\Support\Http\Listing\PageQuery;
use App\Support\Http\Listing\Sorting;
use App\Support\Http\ProblemException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * The materials of an order the user sees (BR-WO-44): found inside the order only (the id of a material of another order of the same company is a 404),
 * removed ones never. The name of who registered it comes with the row. The cost columns are read as they are: it is the presenter that leaves them out
 * for whoever does not hold `finance.view`.
 */
final class WorkOrderMaterials
{
    public function __construct(private readonly WorkOrderLookup $orders) {}

    /** @return Builder<WorkOrderMaterial> */
    private function rows(): Builder
    {
        return WorkOrderMaterial::query()
            ->join('users as author', 'author.id', '=', 'work_order_materials.created_by')
            ->whereNull('work_order_materials.deleted_at')
            ->select('work_order_materials.*', 'author.name as author_name');
    }

    /** @return Builder<WorkOrderMaterial> the query of one page of the order, ordered (the caller pages it) */
    public function forOrder(User $actor, string $workOrderId, PageQuery $page): Builder
    {
        $order = $this->orders->find($workOrderId, $actor);
        $query = $this->rows()->where('work_order_materials.work_order_id', $order->getKey());
        Sorting::apply($query, $page->sorts, ['created_at' => 'work_order_materials.created_at', 'description' => 'work_order_materials.description'], 'work_order_materials.id');

        return $query;
    }

    /** @throws ProblemException 404 when the id is malformed, unknown, removed or of another order */
    public function inOrder(WorkOrder $order, string $materialId): WorkOrderMaterial
    {
        if (! Str::isUuid($materialId)) {
            throw new ProblemException('not_found');
        }

        return $this->rows()->where('work_order_materials.id', $materialId)->where('work_order_materials.work_order_id', $order->getKey())->first()
            ?? throw new ProblemException('not_found');
    }

    /** The row, locked, inside the transaction of an action that has the order locked. @throws ProblemException 404 */
    public function lock(string $workOrderId, string $materialId): WorkOrderMaterial
    {
        if (! Str::isUuid($materialId)) {
            throw new ProblemException('not_found');
        }

        return WorkOrderMaterial::query()->whereKey($materialId)->where('work_order_id', $workOrderId)->whereNull('deleted_at')->lockForUpdate()->first()
            ?? throw new ProblemException('not_found');
    }

    /**
     * What the audit compares: the columns of the material as the database holds them NOW (strings, the line cost the database computed).
     *
     * @return array<string, string|null>
     */
    public function snapshot(string $materialId): array
    {
        $row = WorkOrderMaterial::query()->whereKey($materialId)->firstOrFail();

        return [
            'description' => $row->description,
            'quantity' => (string) $row->quantity,
            'unit' => $row->unit,
            'unit_cost' => $row->unit_cost === null ? null : (string) $row->unit_cost,
            'line_cost' => $row->line_cost === null ? null : (string) $row->line_cost,
        ];
    }

    /** The row as the answer shows it (with the name of who registered it, and the cost the database computed). */
    public function one(string $materialId): WorkOrderMaterial
    {
        return $this->rows()->where('work_order_materials.id', $materialId)->firstOrFail();
    }
}
