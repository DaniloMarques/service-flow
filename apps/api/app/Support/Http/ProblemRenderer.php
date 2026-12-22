<?php

namespace App\Support\Http;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use RedisException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * One place that turns every failure of an API request into an RFC 9457 problem (conventions.md 3 and 7).
 * Internal errors never expose the message, class or trace.
 */
final class ProblemRenderer
{
    public const AUTH_FAILURE_ATTRIBUTE = 'auth_failure';

    public static function appliesTo(Request $request): bool
    {
        return $request->is('api/*', 'sanctum/*') || $request->expectsJson();
    }

    public static function render(Throwable $e, Request $request): JsonResponse
    {
        return match (true) {
            $e instanceof ProblemException => Problem::for($request, $e->problemCode, $e->extensions, $e->headers),
            $e instanceof ValidationException => Problem::for($request, 'validation_failed', [
                'errors' => FieldErrors::from($e->validator, Problem::locale($request)),
            ]),
            $e instanceof AuthenticationException => Problem::for($request, self::authFailureCode($request)),
            $e instanceof TokenMismatchException => Problem::for($request, 'csrf_token_mismatch'),
            // The framework turns an AuthorizationException into an AccessDeniedHttpException before the renderers run, and keeps it as `previous`
            $e instanceof AuthorizationException => Problem::for($request, self::deniedCode($e)),
            $e instanceof AccessDeniedHttpException => Problem::for($request, $e->getPrevious() instanceof AuthorizationException ? self::deniedCode($e->getPrevious()) : 'forbidden'),
            $e instanceof ModelNotFoundException, $e instanceof NotFoundHttpException => Problem::for($request, 'not_found'),
            $e instanceof MethodNotAllowedHttpException => Problem::for($request, 'method_not_allowed', [], ['Allow' => (string) ($e->getHeaders()['Allow'] ?? '')]),
            $e instanceof PostTooLargeException => Problem::for($request, 'payload_too_large'),
            $e instanceof RedisException => Problem::for($request, 'service_unavailable'),
            $e instanceof HttpExceptionInterface => self::fromHttpStatus($request, $e),
            default => Problem::for($request, 'internal_error'),
        };
    }

    /**
     * A Policy may deny with the code of the contract (`Response::deny('', 'owner_protected')`): it is the 403 problem of that
     * code. Any other denial, or a code that is not a 403 of the catalog, is the plain `forbidden`.
     */
    private static function deniedCode(AuthorizationException $e): string
    {
        // A bare `throw new AuthorizationException` has no response, although the docblock of the framework says it always does.
        // @phpstan-ignore nullsafe.neverNull
        $code = $e->response()?->code();

        return is_string($code) && ProblemCatalog::status($code) === 403 ? $code : 'forbidden';
    }

    /** 401 code chosen by the session middleware: session_expired, session_revoked or plain unauthenticated. */
    private static function authFailureCode(Request $request): string
    {
        $code = $request->attributes->get(self::AUTH_FAILURE_ATTRIBUTE);

        return in_array($code, ['session_expired', 'session_revoked'], true) ? $code : 'unauthenticated';
    }

    private static function fromHttpStatus(Request $request, HttpExceptionInterface $e): JsonResponse
    {
        return match ($e->getStatusCode()) {
            400 => Problem::for($request, 'validation_failed'),
            401 => Problem::for($request, 'unauthenticated'),
            403 => Problem::for($request, 'forbidden'),
            404 => Problem::for($request, 'not_found'),
            413 => Problem::for($request, 'payload_too_large'),
            415 => Problem::for($request, 'unsupported_media_type'),
            419 => Problem::for($request, 'csrf_token_mismatch'),
            503 => Problem::for($request, 'service_unavailable'),
            default => Problem::for($request, 'internal_error'),
        };
    }
}
