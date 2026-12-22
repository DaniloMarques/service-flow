<?php

namespace App\Modules\Notifications\Jobs;

use App\Modules\Notifications\InvitationEmail;
use App\Modules\Notifications\Mail\InvitationMail;
use App\Modules\Notifications\MailMode;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Models\NotificationAttempt;
use App\Modules\Notifications\NotificationStatus;
use App\Modules\Tenancy\Jobs\TenantAwareJob;
use App\Modules\Tenancy\TenantContext;
use App\Support\Queue\JobFailure;
use App\Support\Queue\RedactsJobFailures;
use App\Support\Queue\UsesQueueProfile;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Exception\ExceptionInterface as MimeException;
use Throwable;

/**
 * Queue `notifications`: sends the invitation e-mail of one outbox row (US-NOT-01). The payload carries the token, so
 * it is encrypted at rest (ShouldBeEncrypted) and every failure goes out through guarded(), which replaces the token in
 * the exception text before it reaches `failed_jobs` or a log.
 *
 * Idempotent by state (BR-NOT-07): a row that is already `sent`, `cancelled` or `skipped` is not sent again, so a redelivered
 * job or a replay sends one e-mail. The window between "sent by the provider" and "marked sent" is a known risk (sequences.md).
 * Each try is recorded with a sanitized error (the class of the exception, never its text). A transient error is released
 * with the backoff of the queue (about 1 min, 5 min, 30 min, 2 h, 6 h, with jitter); an address the provider refuses for good
 * ends the job at once. When the tries run out the row is `failed` and the invitation shows "falha no envio".
 */
class SendInvitationEmail extends TenantAwareJob implements ShouldBeEncrypted
{
    use RedactsJobFailures, UsesQueueProfile;

    public function __construct(
        string $companyId,
        public readonly string $notificationId,
        public readonly InvitationEmail $email,
        public readonly ?string $requestId = null,
    ) {
        parent::__construct($companyId);
        $this->applyQueueProfile();
        $this->afterCommit();
    }

    public function handle(): void
    {
        $this->guarded(function (): void {
            $notification = Notification::query()->find($this->notificationId);

            if ($notification === null) {
                // Not found in this company: the id belongs to another one, or to nothing. Nothing is sent and trying again is useless (BR-NOT-12).
                $this->fail(new JobFailure('NotificationNotFound', 'The notification is not in the company of the job.'));

                return;
            }

            if (! $notification->status->isOpen()) {
                return;
            }

            $notification->forceFill(['status' => NotificationStatus::Sending, 'attempts' => $notification->attempts + 1])->save();

            try {
                Mail::to($notification->recipient_email)->send(new InvitationMail($this->email, $this->link()));
            } catch (Throwable $e) {
                if ($this->recordFailure($notification, $e)) {
                    return;
                }

                throw $e;
            }

            $notification->forceFill(['status' => NotificationStatus::Sent, 'provider' => MailMode::provider(), 'sent_at' => now(), 'next_attempt_at' => null, 'last_error' => null])->save();
            $this->attempt($notification, 'sent');
        });
    }

    /** Runs when the tries are used up or the error was permanent: the row ends `failed` (the job has no tenant context here). */
    public function failed(Throwable $exception): void
    {
        app(TenantContext::class)->run($this->companyId, function (): void {
            Notification::query()->whereKey($this->notificationId)->whereIn('status', ['queued', 'sending', 'retrying'])
                ->update(['status' => NotificationStatus::Failed, 'next_attempt_at' => null]);
        });

        // The class only: the text of a mail transport can echo the recipient or the link.
        Log::warning('notifications.invitation_email_failed', [
            'notification_id' => $this->notificationId,
            'company_id' => $this->companyId,
            'exception' => $exception instanceof JobFailure ? $exception->originalClass : $exception::class,
            'request_id' => $this->requestId,
        ]);
    }

    protected function profileQueue(): string
    {
        return 'notifications';
    }

    protected function secrets(): array
    {
        return [$this->email->token, $this->link()];
    }

    private function link(): string
    {
        return rtrim((string) config('app.url'), '/').'/invite/'.$this->email->token;
    }

    /** Records the try; true when the error is permanent and the job was ended here (no retry). */
    private function recordFailure(Notification $notification, Throwable $e): bool
    {
        $permanent = $this->isPermanent($e);

        $notification->forceFill([
            'status' => $permanent ? NotificationStatus::Failed : NotificationStatus::Retrying,
            'next_attempt_at' => $permanent ? null : now()->addSeconds($this->nextDelay($notification->attempts)),
            'last_error' => $e::class,
        ])->save();
        $this->attempt($notification, $permanent ? 'permanent' : 'retryable', $e::class);

        if ($permanent) {
            // No retry for an address the provider refuses for good (BR-NOT-06): the job is over, once, with the redacted text.
            $this->fail(new JobFailure($e::class, $this->redact($e->getMessage())));
        }

        return $permanent;
    }

    private function attempt(Notification $notification, string $outcome, ?string $error = null): void
    {
        NotificationAttempt::query()->create([
            'notification_id' => $notification->getKey(),
            'attempted_at' => now(),
            'outcome' => $outcome,
            'error' => $error,
        ]);
    }

    /** A malformed address, or a 5xx answer of the SMTP server: trying again cannot help. */
    private function isPermanent(Throwable $e): bool
    {
        if ($e instanceof MimeException) {
            return true;
        }

        return $e instanceof TransportExceptionInterface && preg_match('/got code "5\d\d"/', $e->getMessage()) === 1;
    }

    private function nextDelay(int $attempt): int
    {
        $delays = $this->backoff();

        return $delays[min($attempt, count($delays)) - 1] ?? 60;
    }
}
