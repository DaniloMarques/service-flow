<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Actions\CreateInvitation;
use App\Modules\Identity\Actions\ResendInvitation;
use App\Modules\Identity\Actions\RevokeInvitation;
use App\Modules\Identity\Http\Requests\CreateInvitationRequest;
use App\Modules\Identity\Http\Requests\ListInvitationsRequest;
use App\Modules\Identity\Http\Resources\InvitationResource;
use App\Modules\Identity\Invitations\InvitationQuery;
use App\Modules\Identity\Models\User;
use App\Support\Http\Listing\PagedResponse;
use App\Support\Http\Listing\Sorting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class InvitationController extends Controller
{
    public function index(ListInvitationsRequest $request, InvitationQuery $invitations): JsonResponse
    {
        $page = $request->pageQuery();
        $query = $invitations->query();

        if ($request->filled('status')) {
            $invitations->whereStatus($query, (string) $request->validated('status'));
        }
        if ($request->filled('search')) {
            $query->where('invitations.email', 'ilike', '%'.addcslashes((string) $request->validated('search'), '\\%_').'%');
        }
        Sorting::apply($query, $page->sorts, ['created_at' => 'invitations.created_at', 'email' => 'invitations.email', 'expires_at' => 'invitations.expires_at'], 'invitations.id');

        return PagedResponse::make($query, $page, fn ($invitation): array => InvitationResource::make($invitation)->resolve(), $request);
    }

    public function store(CreateInvitationRequest $request, CreateInvitation $create, InvitationQuery $invitations): JsonResponse
    {
        $invitation = $create->handle($this->actor($request), (string) $request->validated('email'), (string) $request->validated('role_key'));

        return InvitationResource::make($invitations->find((string) $invitation->getKey()))
            ->response()->setStatusCode(201)->header('Location', '/api/v1/invitations');
    }

    public function resend(Request $request, string $invitationId, ResendInvitation $resend, InvitationQuery $invitations): JsonResponse
    {
        $invitation = $resend->handle($this->actor($request), $invitationId);

        return InvitationResource::make($invitations->find((string) $invitation->getKey()))->response();
    }

    public function revoke(Request $request, string $invitationId, RevokeInvitation $revoke): Response
    {
        $revoke->handle($this->actor($request), $invitationId);

        return response()->noContent();
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
