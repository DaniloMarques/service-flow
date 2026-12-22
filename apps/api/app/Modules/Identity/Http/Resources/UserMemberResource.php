<?php

namespace App\Modules\Identity\Http\Resources;

use App\Modules\Identity\Models\CompanyUser;
use App\Support\Http\Instant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * UserMember of the contract: a company link with the name and e-mail of the account. Built from a row of `Members::query()`.
 * `$technicianId` comes from the TechnicianLifecycle of the caller (one lookup for a whole page).
 *
 * @property-read CompanyUser $resource
 */
final class UserMemberResource extends JsonResource
{
    public function __construct($resource, private readonly string $currentUserId, private readonly ?string $technicianId = null)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $member = $this->resource;

        return [
            'id' => (string) $member->user_id,
            'name' => (string) $member->getAttribute('member_name'),
            'email' => (string) $member->getAttribute('member_email'),
            'role_key' => $member->role_key,
            'status' => $member->status,
            'joined_at' => Instant::format($member->joined_at),
            'deactivated_at' => Instant::formatOrNull($member->deactivated_at),
            'technician_id' => $this->technicianId,
            'is_current_user' => (string) $member->user_id === $this->currentUserId,
        ];
    }
}
