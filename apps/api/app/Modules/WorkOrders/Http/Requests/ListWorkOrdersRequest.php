<?php

namespace App\Modules\WorkOrders\Http\Requests;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Validator;

/**
 * Query of `GET /work-orders` (listWorkOrders): the shared filters plus the tab (`view`), the customer and the period of the completion.
 * The tabs depend on the role (SCR-08 and SCR-12): the office has `all` (default), `overdue` and `no_due_date`; the Technician has `active`
 * (default) and `completed` and nothing else. A tab of the other role is a 422 (the contract), and so is a period of more than 366 days.
 */
class ListWorkOrdersRequest extends WorkOrderFilterRequest
{
    public const OFFICE_VIEWS = ['all', 'overdue', 'no_due_date'];

    public const FIELD_VIEWS = ['active', 'completed'];

    protected function sortableFields(): array
    {
        return ['number', 'priority', 'scheduled_at', 'due_at', 'created_at', 'status_changed_at'];
    }

    protected function defaultSort(): string
    {
        return '-number';
    }

    protected function filterRules(): array
    {
        return [
            ...parent::filterRules(),
            'view' => ['bail', 'sometimes', 'string', 'in:all,overdue,no_due_date,active,completed'],
            'customer_id' => ['sometimes', 'uuid'],
            'completed_from' => ['bail', 'sometimes', 'string', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'],
            'completed_to' => ['bail', 'sometimes', 'string', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'],
        ];
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $data = $validator->getData();

            if (isset($data['view']) && is_string($data['view']) && ! $validator->errors()->has('view') && ! in_array($data['view'], $this->viewsOfTheRole(), true)) {
                $validator->errors()->add('view', 'invalid_choice');
            }

            if (isset($data['completed_from'], $data['completed_to']) && ! $validator->errors()->hasAny(['completed_from', 'completed_to'])) {
                $from = CarbonImmutable::parse((string) $data['completed_from']);
                $to = CarbonImmutable::parse((string) $data['completed_to']);
                if ($to < $from || $from->diffInDays($to) > 365) {
                    $validator->errors()->add('completed_to', 'out_of_range');
                }
            }
        }];
    }

    /** @return list<string> the tabs the role of the user may ask for, the default first */
    public function viewsOfTheRole(): array
    {
        $user = $this->user();

        return $user instanceof User && app(PermissionChecker::class)->scope($user, 'work_orders.view') === 'own' ? [...self::FIELD_VIEWS] : [...self::OFFICE_VIEWS];
    }

    /** @return array<string, mixed> */
    public function orderFilters(): array
    {
        $filters = parent::orderFilters();
        $filters['view'] ??= $this->viewsOfTheRole()[0];

        return $filters;
    }
}
