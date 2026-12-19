<?php

namespace App\Modules\Identity\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Authentication events as structured logs: nothing goes to audit_logs in the MVP.
 * Context is limited to ids, the client IP and a reason code. Never an e-mail, password, token or cookie.
 * request_id is added by the shared log context (AssignRequestId). Retention of these logs is 90 days (BR-SEC-04).
 */
final class AuthEvents
{
    /**
     * @param  array<string, scalar|null>  $extra
     */
    public function log(string $event, Request $request, ?string $userId = null, ?string $companyId = null, array $extra = []): void
    {
        Log::info($event, array_filter([
            'event' => $event,
            'user_id' => $userId,
            'company_id' => $companyId,
            'ip' => $request->ip(),
            ...$extra,
        ], fn (mixed $value): bool => $value !== null));
    }
}
