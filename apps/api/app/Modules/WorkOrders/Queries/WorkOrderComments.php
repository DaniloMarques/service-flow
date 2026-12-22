<?php

namespace App\Modules\WorkOrders\Queries;

use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\WorkOrders\Models\WorkOrderComment;
use App\Support\Http\Listing\CursorQuery;
use App\Support\Http\Listing\CursorResponse;
use Illuminate\Support\Collection;

/**
 * The comments of one order, oldest first, by cursor (listWorkOrderComments, US-WO-25): `(created_at, id)` is total, so a page never repeats or
 * skips a comment whatever is written while the user reads. Whoever sees the order sees its comments: the order is found through the visibility of the
 * user first (404 for another company, another technician, an id that does not exist), and the cursor is bound to the company and to the order.
 * The name and the role of the author come with the row (one query).
 */
final class WorkOrderComments
{
    private const ORDER = [['work_order_comments.created_at', 'asc'], ['work_order_comments.id', 'asc']];

    public function __construct(private readonly WorkOrderLookup $orders, private readonly TenantContext $tenant) {}

    /**
     * @return array{rows: Collection<int, WorkOrderComment>, has_more: bool, next_cursor: string|null}
     */
    public function page(User $actor, string $workOrderId, CursorQuery $page): array
    {
        $order = $this->orders->find($workOrderId, $actor);

        $query = WorkOrderComment::query()
            ->join('users as author', 'author.id', '=', 'work_order_comments.author_user_id')
            ->join('company_user as author_link', fn ($join) => $join->on('author_link.company_id', '=', 'work_order_comments.company_id')->on('author_link.user_id', '=', 'work_order_comments.author_user_id'))
            ->where('work_order_comments.work_order_id', $order->getKey())
            ->select('work_order_comments.*', 'author.name as author_name', 'author_link.role_key as author_role_key');

        /** @var array{rows: Collection<int, WorkOrderComment>, has_more: bool, next_cursor: string|null} */
        return CursorResponse::slice($query, self::ORDER, $page, $this->tenant->id().'|comments|'.$order->getKey());
    }

    /** One comment as the list reads it (name and role of the author), for the answer of the creation. */
    public function one(string $id): WorkOrderComment
    {
        return WorkOrderComment::query()
            ->join('users as author', 'author.id', '=', 'work_order_comments.author_user_id')
            ->join('company_user as author_link', fn ($join) => $join->on('author_link.company_id', '=', 'work_order_comments.company_id')->on('author_link.user_id', '=', 'work_order_comments.author_user_id'))
            ->where('work_order_comments.id', $id)
            ->select('work_order_comments.*', 'author.name as author_name', 'author_link.role_key as author_role_key')
            ->firstOrFail();
    }
}
