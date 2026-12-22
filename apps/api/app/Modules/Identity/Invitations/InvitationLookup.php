<?php

namespace App\Modules\Identity\Invitations;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Finds an invitation by its token without knowing the tenant (the public acceptance, data-model.md 5.4). It calls the
 * SECURITY DEFINER function `auth_find_invitation`, owned by `sf_maintenance`: it answers for one exact hash
 * and returns the few columns the acceptance needs. Afterwards the caller sets the tenant of `company_id` and goes on as `sf_app`.
 */
final class InvitationLookup
{
    /**
     * The invitation that the token opens, or null for a token that is malformed, unknown, used, replaced or expired:
     * the caller cannot tell these apart, which is the point (410 invitation_invalid, no probing).
     */
    public function find(string $token): ?FoundInvitation
    {
        if (! InvitationToken::isWellFormed($token)) {
            return null;
        }

        $row = DB::selectOne('select * from auth_find_invitation(?)', [InvitationToken::hash($token)]);

        if ($row === null || $row->accepted_at !== null || CarbonImmutable::parse($row->expires_at)->isPast()) {
            return null;
        }

        return new FoundInvitation($row->id, $row->company_id, $row->email, $row->role_key, CarbonImmutable::parse($row->expires_at), $row->created_by);
    }
}
