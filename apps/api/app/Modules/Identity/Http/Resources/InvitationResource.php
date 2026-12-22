<?php

namespace App\Modules\Identity\Http\Resources;

use App\Modules\Identity\Models\Invitation;
use App\Modules\Notifications\NotificationStatus;
use App\Support\Http\Instant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Invitation of the contract, from a row of `InvitationQuery::query()`. The state is derived; `delivery_status` is the state of
 * the latest message (queued, sent, sent_mock, failed) and is null once accepted. Nothing here can say that an acceptance was
 * refused for a conflict of companies (BR-USR-11): the row does not change when it is. The token and its hash never appear.
 *
 * @property-read Invitation $resource
 */
final class InvitationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $invitation = $this->resource;
        $status = $invitation->getAttribute('message_status');

        return [
            'id' => (string) $invitation->getKey(),
            'email' => $invitation->email,
            'role_key' => $invitation->role_key,
            'status' => $invitation->derivedStatus(),
            'delivery_status' => $invitation->accepted_at !== null || ! is_string($status)
                ? null
                : NotificationStatus::from($status)->deliveryStatus($invitation->getAttribute('message_provider')),
            'expires_at' => Instant::format($invitation->expires_at),
            'last_sent_at' => Instant::formatOrNull($invitation->last_sent_at),
            'accepted_at' => Instant::formatOrNull($invitation->accepted_at),
            'created_by' => ['id' => (string) $invitation->created_by, 'name' => (string) $invitation->getAttribute('inviter_name')],
            'created_at' => Instant::format($invitation->created_at),
        ];
    }
}
