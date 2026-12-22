<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Actions\ChangeUserRole;
use App\Modules\Identity\Actions\DeactivateUser;
use App\Modules\Identity\Actions\ReactivateUser;
use App\Modules\Identity\Contracts\TechnicianLifecycle;
use App\Modules\Identity\Http\Requests\ChangeRoleRequest;
use App\Modules\Identity\Http\Requests\ListUsersRequest;
use App\Modules\Identity\Http\Resources\UserMemberResource;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Users\Members;
use App\Support\Http\Listing\PagedResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserController extends Controller
{
    public function index(ListUsersRequest $request, Members $members, TechnicianLifecycle $technicians): JsonResponse
    {
        $page = $request->pageQuery();
        /** @var array<string, string> $profiles user id => technician profile id, filled by the callback below */
        $profiles = [];

        return PagedResponse::make(
            $members->filtered($request->filters(), $page),
            $page,
            function ($member) use ($request, &$profiles): array {
                return UserMemberResource::make($member, $this->currentUserId($request), $profiles[(string) $member->user_id] ?? null)->resolve();
            },
            $request,
            // One lookup for the page, not one per row
            function (array $rows) use ($technicians, &$profiles): void {
                $profiles = $technicians->profileIds(array_map(fn ($member): string => (string) $member->user_id, $rows));
            },
        );
    }

    public function show(Request $request, string $userId, Members $members, TechnicianLifecycle $technicians): JsonResponse
    {
        return $this->present($request, $members->find($userId), $technicians);
    }

    public function changeRole(ChangeRoleRequest $request, string $userId, ChangeUserRole $change, TechnicianLifecycle $technicians): JsonResponse
    {
        return $this->present($request, $change->handle($this->actor($request), $userId, (string) $request->validated('role_key')), $technicians);
    }

    public function deactivate(Request $request, string $userId, DeactivateUser $deactivate, TechnicianLifecycle $technicians): JsonResponse
    {
        return $this->present($request, $deactivate->handle($this->actor($request), $userId), $technicians);
    }

    public function reactivate(Request $request, string $userId, ReactivateUser $reactivate, TechnicianLifecycle $technicians): JsonResponse
    {
        return $this->present($request, $reactivate->handle($this->actor($request), $userId), $technicians);
    }

    private function present(Request $request, mixed $member, TechnicianLifecycle $technicians): JsonResponse
    {
        $id = (string) $member->user_id;

        return UserMemberResource::make($member, $this->currentUserId($request), $technicians->profileIds([$id])[$id] ?? null)->response();
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }

    private function currentUserId(Request $request): string
    {
        return (string) $this->actor($request)->getKey();
    }
}
