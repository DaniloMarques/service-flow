<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Auth\AuthEvents;
use App\Modules\Identity\Auth\SessionManager;
use App\Modules\Identity\Contracts\ActiveCompanyResolver;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Support\Http\Problem;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware "tenant": creates the TenantContext from the authenticated user and the active
 * company, revalidating the active link on every request (auth-authz.md 6 and 10). The tenant never
 * comes from the client (BR-TEN-02). The context is cleared when the request ends, also on exception.
 */
final class ApplyTenantContext
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ActiveCompanyResolver $resolver,
        private readonly SessionManager $sessions,
        private readonly AuthEvents $events,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Start of the request: whatever the session held before is dropped (fail closed).
        $this->tenant->clear(force: true);

        $user = $request->user();
        $companyId = $user instanceof User ? $this->resolver->resolve($request, $user) : null;

        if (! $user instanceof User || $companyId === null) {
            return Problem::for($request, 'unauthenticated');
        }

        // The link is read through the "own account" branch of the company_user policy.
        $this->tenant->setUser($user->getKey());
        $roleKey = CompanyUser::ofAccount($user->getKey())
            ->where('company_id', $companyId)
            ->where('status', 'active')
            ->value('role_key');

        if (! is_string($roleKey)) {
            // The active link is gone or inactive (BR-USR-06): the session ends now, on this request.
            $this->tenant->clear();
            $this->events->log('auth.session.ended', $request, (string) $user->getKey(), $companyId, ['reason' => 'session_revoked']);
            if ($request->hasSession()) {
                $this->sessions->end($request);
            }

            return Problem::for($request, 'session_revoked');
        }

        $this->tenant->set($companyId, $user->getKey(), $roleKey);

        try {
            return $next($request);
        } finally {
            $this->tenant->clear();
        }
    }

    public function terminate(Request $request, Response $response): void
    {
        $this->tenant->clear();
    }
}
