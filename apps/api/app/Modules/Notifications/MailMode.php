<?php

namespace App\Modules\Notifications;

/**
 * Whether outgoing e-mail reaches a real provider (US-NOT-02, BR-NOT-11). The `log` and `array` drivers write the
 * message somewhere and send nothing: the notification is still marked `sent`, with that provider, and the interface says
 * "demonstration" (`sent_mock`, `email_delivery_mode: demo`). SMTP (Mailpit locally) and the hosted providers are real.
 */
final class MailMode
{
    private const DEMO_DRIVERS = ['log', 'array'];

    /** Name of the mailer that sends, stored in `notifications.provider`. */
    public static function provider(): string
    {
        return (string) config('mail.default');
    }

    public static function isDemo(?string $provider = null): bool
    {
        return in_array($provider ?? self::provider(), self::DEMO_DRIVERS, true);
    }

    /** `live` or `demo`, the value of `email_delivery_mode` in the contract. */
    public static function deliveryMode(): string
    {
        return self::isDemo() ? 'demo' : 'live';
    }
}
