<?php

namespace App\Modules\Notifications;

/** The states of `notifications.status` (data-model.md 7.24, BR-NOT-05). */
enum NotificationStatus: string
{
    case Queued = 'queued';
    case Sending = 'sending';
    case Sent = 'sent';
    case Retrying = 'retrying';
    case Failed = 'failed';
    case Skipped = 'skipped';
    case Cancelled = 'cancelled';

    /** The states in which a job may still send the message. */
    public function isOpen(): bool
    {
        return in_array($this, [self::Queued, self::Sending, self::Retrying], true);
    }

    /**
     * What the invitation list shows (`delivery_status` of the contract): queued, sent, sent_mock or failed.
     */
    public function deliveryStatus(?string $provider): string
    {
        return match ($this) {
            self::Queued, self::Sending, self::Retrying => 'queued',
            self::Sent => MailMode::isDemo($provider) ? 'sent_mock' : 'sent',
            self::Failed, self::Skipped, self::Cancelled => 'failed',
        };
    }
}
