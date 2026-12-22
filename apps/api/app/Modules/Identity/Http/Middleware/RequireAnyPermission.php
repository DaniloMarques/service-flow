<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\Identity\Rbac\PermissionMatrix;
use App\Support\Http\Problem;
use Closure;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware "permission-any:code,code,...": 403 unless the active role holds AT LEAST ONE of the listed permissions. For the routes whose
 * permission depends on what is asked in the body (`POST /work-orders/{id}/transitions` has one permission per `action`) or that accept two
 * (`PUT /work-orders/{id}/result`: `work_orders.update_status` or `work_orders.update`): the route keeps out whoever holds none of them, and the Policy of
 * the order asks for the exact one AFTER the 404 of the visibility, which the contract puts before the 403 (auth-authz.md 11). The one that
 * decides is never this middleware.
 */
final class RequireAnyPermission
{
    public function __construct(private readonly PermissionChecker $checker) {}

    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        foreach ($permissions as $permission) {
            if (! PermissionMatrix::has($permission)) {
                throw new LogicException("Unknown permission [$permission] on route middleware.");
            }
        }

        $user = $request->user();

        if (! $user instanceof User || ! array_filter($permissions, fn (string $permission): bool => $this->checker->allows($user, $permission))) {
            return Problem::for($request, 'forbidden');
        }

        return $next($request);
    }
}
