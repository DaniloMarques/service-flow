<?php

namespace App\Modules\Notifications\Actions;

use App\Modules\Notifications\InvitationEmail;
use App\Modules\Notifications\Jobs\SendInvitationEmail;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\NotificationStatus;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The outbox write of the invitation e-mail (BR-NOT-04, sequences.md section 4): the `queued` row is made in the transaction
 * of the invitation, and the job is dispatched with the connection's after commit rule, so a rollback leaves neither a row nor
 * a job. The dedup key names the company, the event, the invitation, the token version and the recipient, so the same fact
 * dispatched twice finds its own row (BR-NOT-07) while a resend (a new token) is a new message.
 */
final class QueueInvitationEmail
{
    public function __construct(private readonly TenantContext $tenant, private readonly Request $request) {}

    public function handle(InvitationEmail $email): Notification
    {
        $companyId = $this->tenant->id();

        return DB::transaction(function () use ($email, $companyId): Notification {
            $notification = Notification::query()->firstOrCreate(
                ['dedup_key' => hash('sha256', implode('|', [$companyId, 'user_invitation', $email->invitationId, $email->tokenHash, $email->recipientEmail, 'email']))],
                [
                    'type' => 'user_invitation',
                    'channel' => 'email',
                    'recipient_email' => $email->recipientEmail,
                    'subject_type' => 'invitation',
                    'subject_id' => $email->invitationId,
                    'locale' => $email->locale,
                    'status' => NotificationStatus::Queued,
                ],
            );

            if ($notification->wasRecentlyCreated) {
                $requestId = $this->request->attributes->get('request_id');
                dispatch(new SendInvitationEmail($companyId, (string) $notification->getKey(), $email, is_string($requestId) ? $requestId : null));
            }

            return $notification;
        });
    }
}
