<?php

namespace App\Modules\WorkOrders\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\WorkOrders\Models\WorkOrderComment;
use App\Modules\WorkOrders\Queries\WorkOrderComments;
use App\Modules\WorkOrders\Support\OrderLocks;
use App\Modules\WorkOrders\Support\StateGuard;
use App\Modules\WorkOrders\Support\WorkOrderStatuses;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;

/**
 * Comments on an order (US-WO-25, BR-WO-40, BR-WO-41): plain text with author and instant, append-only. The order is locked while the comment is
 * written, so a comment cannot slip in after the order was closed or cancelled (`work_order_locked`, BR-WO-31); every other status takes it, `completed`
 * included. The visibility `customer` is for whoever holds `work_orders.comment_public` (403 `field_forbidden`, the Technician never). The event
 * `comment_added` carries the id of the comment and never its text (data-model.md 6.3).
 */
final class CreateWorkOrderComment
{
    public function __construct(
        private readonly OrderLocks $locks,
        private readonly StateGuard $guard,
        private readonly RecordAuditEvent $audit,
        private readonly PermissionChecker $permissions,
        private readonly WorkOrderComments $comments,
    ) {}

    /**
     * @param  array<string, mixed>  $data  the validated body
     *
     * @throws ProblemException 403 `field_forbidden`, 404, 409 `work_order_locked`
     */
    public function handle(User $actor, string $workOrderId, array $data): WorkOrderComment
    {
        $visibility = (string) ($data['visibility'] ?? 'internal');
        if ($visibility === 'customer' && ! $this->permissions->allows($actor, 'work_orders.comment_public')) {
            throw new ProblemException('field_forbidden', ['field' => 'visibility']);
        }

        $id = DB::transaction(function () use ($actor, $workOrderId, $data, $visibility): string {
            $order = $this->locks->lock($workOrderId, $actor);
            $this->guard->inStatus($order, $actor, 'comment', WorkOrderStatuses::WRITABLE, null);

            $comment = WorkOrderComment::query()->create([
                'work_order_id' => $order->getKey(),
                'author_user_id' => $actor->getKey(),
                'body' => (string) $data['body'],
                'visibility' => $visibility,
            ]);
            $this->audit->handle('work_order.comment_added', (string) $order->getKey(), ['comment_id' => ['old' => null, 'new' => $comment->getKey()]]);

            return (string) $comment->getKey();
        });

        return $this->comments->one($id);
    }
}
