<?php

namespace App\Modules\Notifications\Actions;

use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\NotificationStatus;

/**
 * Cancels the messages of a subject that are still waiting to leave (queued, sending, retrying): the invitation was revoked,
 * accepted or replaced by a resend, so a job that is yet to run must not send the old link (sequences.md section 4). A message
 * already sent or failed is history and stays as it is. Runs in the transaction of the fact that makes it obsolete.
 */
final class CancelOpenNotifications
{
    public function handle(string $subjectType, string $subjectId): int
    {
        return Notification::query()
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->whereIn('status', [NotificationStatus::Queued->value, NotificationStatus::Sending->value, NotificationStatus::Retrying->value])
            ->update(['status' => NotificationStatus::Cancelled->value, 'next_attempt_at' => null]);
    }
}
