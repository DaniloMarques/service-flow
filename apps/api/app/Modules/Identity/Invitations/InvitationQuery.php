<?php

namespace App\Modules\Identity\Invitations;

use App\Modules\Identity\Models\Invitation;
use App\Modules\Notifications\Models\Notification;
use App\Support\Http\ProblemException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * The invitations of the active company with what the screen shows next to them: the name of who invited (the one join to
 * `users`, through the link that is the foreign key) and the state of the latest message of the outbox (`delivery_status`).
 */
final class InvitationQuery
{
    /** @return Builder<Invitation> */
    public function query(): Builder
    {
        $latest = fn (string $column) => Notification::query()
            ->select($column)
            ->where('subject_type', 'invitation')
            ->whereColumn('subject_id', 'invitations.id')
            ->orderByDesc('created_at')->orderByDesc('id')->limit(1);

        return Invitation::query()
            ->join('users as inviters', 'inviters.id', '=', 'invitations.created_by')
            ->select('invitations.*', 'inviters.name as inviter_name')
            ->addSelect(['message_status' => $latest('status'), 'message_provider' => $latest('provider')]);
    }

    /** @throws ProblemException 404 when the id is not an invitation of this company */
    public function find(string $invitationId): Invitation
    {
        $invitation = Str::isUuid($invitationId) ? $this->query()->where('invitations.id', $invitationId)->first() : null;

        return $invitation ?? throw new ProblemException('not_found');
    }

    /**
     * The derived state as a condition (the same rule as Invitation::derivedStatus()).
     *
     * @param  Builder<Invitation>  $query
     */
    public function whereStatus(Builder $query, string $status): void
    {
        match ($status) {
            Invitation::ACCEPTED => $query->whereNotNull('invitations.accepted_at'),
            Invitation::EXPIRED => $query->whereNull('invitations.accepted_at')->where('invitations.expires_at', '<=', now()),
            default => $query->whereNull('invitations.accepted_at')->where('invitations.expires_at', '>', now()),
        };
    }
}
