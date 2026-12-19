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
 * Route middleware "permission:code[,code]": 403 unless the active role holds every listed permission
 * (BR-PER-01). A code that is not in the matrix is a configuration error and fails loudly.
 */
final class RequirePermission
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

        foreach ($permissions as $permission) {
            if (! $user instanceof User || ! $this->checker->allows($user, $permission)) {
                return Problem::for($request, 'forbidden');
            }
        }

        return $next($request);
    }
}
