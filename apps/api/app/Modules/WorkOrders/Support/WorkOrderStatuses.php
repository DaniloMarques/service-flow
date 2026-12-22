<?php

namespace App\Modules\WorkOrders\Support;

/**
 * The eight statuses of the workflow (business-rules.md section 14) and the groups of them that the rules talk about.
 * The groups are written once here: the overdue test, the blocking of an archive, the tabs of the list and the board all read them.
 */
final class WorkOrderStatuses
{
    public const OPEN = 'open';

    public const ASSIGNED = 'assigned';

    public const SCHEDULED = 'scheduled';

    public const IN_PROGRESS = 'in_progress';

    public const WAITING = 'waiting';

    public const COMPLETED = 'completed';

    public const CLOSED = 'closed';

    public const CANCELLED = 'cancelled';

    /** The columns of the board, in the order of the workflow (UX-26); `closed` and `cancelled` only on request. */
    public const ALL = ['open', 'assigned', 'scheduled', 'in_progress', 'waiting', 'completed', 'closed', 'cancelled'];

    /** Not yet done with: the statuses in which an order can be overdue (BR-WO-14) and that count as "active" for a customer (BR-CUS-12). */
    public const PENDING = ['open', 'assigned', 'scheduled', 'in_progress', 'waiting'];

    /** The statuses in which the comments and the attachments of an order may be written: everything but the two that are read only (BR-WO-31). */
    public const WRITABLE = ['open', 'assigned', 'scheduled', 'in_progress', 'waiting', 'completed'];

    /** The statuses in which a material may be registered, edited or removed: from the visit until the closing (BR-WO-44). */
    public const MATERIALS = ['in_progress', 'waiting', 'completed'];

    /** What stops the archive of a customer: pending, and completed (not yet closed, BR-CUS-12). */
    public const BLOCKS_CUSTOMER = ['open', 'assigned', 'scheduled', 'in_progress', 'waiting', 'completed'];

    /** An order the technician still has to work on (BR-TEC-03): it stops his deactivation, and it is the tab "active" of SCR-12. */
    public const BLOCKS_TECHNICIAN = ['assigned', 'scheduled', 'in_progress', 'waiting'];

    /** The tab "completed" of SCR-12: the cancelled ones are in neither tab. */
    public const FINISHED = ['completed', 'closed'];

    /** Read only: no field, assignment, comment, attachment or material changes any more (BR-WO-31). */
    public const LOCKED = ['closed', 'cancelled'];

    public static function isLocked(string $status): bool
    {
        return in_array($status, self::LOCKED, true);
    }
}
