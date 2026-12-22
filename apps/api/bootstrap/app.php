<?php

use App\Http\Middleware\AssignRequestId;
use App\Modules\Identity\Http\Middleware\ApplyAuthenticatedRateLimit;
use App\Modules\Identity\Http\Middleware\ApplyCompanyRateLimit;
use App\Modules\Identity\Http\Middleware\ApplyDocumentWriteRateLimit;
use App\Modules\Identity\Http\Middleware\ApplyRouteRateLimits;
use App\Modules\Identity\Http\Middleware\ApplyTenantContext;
use App\Modules\Identity\Http\Middleware\AttachSessionHeaders;
use App\Modules\Identity\Http\Middleware\ConfigureCookiePolicy;
use App\Modules\Identity\Http\Middleware\EnforceSessionLimits;
use App\Modules\Identity\Http\Middleware\EnsureJsonRequest;
use App\Modules\Identity\Http\Middleware\EnsureTrustedOrigin;
use App\Modules\Identity\Http\Middleware\RequireAnyPermission;
use App\Modules\Identity\Http\Middleware\RequirePermission;
use App\Modules\Identity\Http\Middleware\RestoreRememberedSession;
use App\Modules\Identity\Http\Middleware\StartApiSession;
use App\Support\Http\ProblemException;
use App\Support\Http\ProblemRenderer;
use App\Support\Logging\DatabaseErrorReport;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Session\Middleware\AuthenticatesSessions;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        then: function (): void {
            // Cookie, session and CSRF routes: /sanctum/csrf-cookie and /api/v1/** (group "stateful").
            Route::middleware('stateful')->group(base_path('routes/stateful.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Trust the Nginx proxy for X-Forwarded-* (TRUSTED_PROXIES, "*" only inside the Compose network)
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig (read before config is available; plain process env)
        $proxies = (string) env('TRUSTED_PROXIES', '');
        $middleware->trustProxies(at: $proxies === '*' ? '*' : array_filter(explode(',', $proxies)));
        $middleware->prepend(AssignRequestId::class);
        $middleware->alias([
            'tenant' => ApplyTenantContext::class,
            'permission' => RequirePermission::class,
            'permission-any' => RequireAnyPermission::class,
            'limit' => ApplyAuthenticatedRateLimit::class,
            'limit-company' => ApplyCompanyRateLimit::class,
            'limit-document-write' => ApplyDocumentWriteRateLimit::class,
        ]);
        // Single origin behind the proxy (ADR-0003): no CORS headers needed
        $middleware->remove(HandleCors::class);
        $middleware->redirectGuestsTo(fn () => null);

        // Order of the stateful group follows the contract: 429 (limits by IP and e-mail), then body rules, cookies,
        // session, 419 (origin and CSRF token), the remembered device, the session limits; `auth` (401), the tenant (404 and
        // 403 come from routes), then per user limits run as route middleware.
        $middleware->group('stateful', [
            ApplyRouteRateLimits::class,
            EnsureJsonRequest::class,
            ConfigureCookiePolicy::class,
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartApiSession::class,
            AttachSessionHeaders::class,
            EnsureTrustedOrigin::class,
            PreventRequestForgery::class,
            RestoreRememberedSession::class,
            EnforceSessionLimits::class,
            SubstituteBindings::class,
        ]);
        // Laravel sorts route middleware by this list. The default one puts every limiter behind StartSession, and knows
        // nothing about `tenant` and `permission`. This one is the order of auth-authz.md 10:
        // 429 (IP, e-mail), cookies and session, 401, 429 (user), tenant context, 404 (route binding), 403 (permission).
        $middleware->priority([
            ApplyRouteRateLimits::class,
            HandlePrecognitiveRequests::class,
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ShareErrorsFromSession::class,
            AuthenticatesRequests::class,
            ApplyAuthenticatedRateLimit::class,
            ApplyTenantContext::class,
            ApplyCompanyRateLimit::class,
            ApplyDocumentWriteRateLimit::class,
            ThrottleRequests::class,
            ThrottleRequestsWithRedis::class,
            AuthenticatesSessions::class,
            SubstituteBindings::class,
            RequirePermission::class,
            RequireAnyPermission::class,
            Authorize::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Expected answers (invalid credentials, invalid reset token) are not errors: they are not reported
        $exceptions->dontReport(ProblemException::class);
        // A database error is logged without the values bound to the query or the row PostgreSQL names: the default report would
        // A callback that returns false stops the default report, which is what we want exactly when a database error is in the chain
        $exceptions->report(fn (Throwable $e) => DatabaseErrorReport::report($e) ? false : null);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => ProblemRenderer::appliesTo($request),
        );
        // Every API failure is an RFC 9457 problem with a stable code and the request id (conventions.md 3.2)
        $exceptions->render(fn (Throwable $e, Request $request) => ProblemRenderer::appliesTo($request)
            ? ProblemRenderer::render($e, $request)
            : null);
    })->create();
