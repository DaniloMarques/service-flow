<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Auth\AccountDirectory;
use App\Modules\Identity\Auth\AuthEvents;
use App\Modules\Identity\Jobs\SendPasswordResetMail;
use Illuminate\Http\Request;

/**
 * Forgot password (FLW-02, BR-USR-08). The same work happens for any e-mail: one account lookup and one job on the
 * queue; the job does nothing when there is no account. The response is the same 202 either way. The reset token
 * is created inside the worker, so it never travels in a payload or a log.
 */
final class RequestPasswordReset
{
    public function __construct(private readonly AccountDirectory $accounts, private readonly AuthEvents $events) {}

    public function handle(Request $request, string $email): void
    {
        $user = $this->accounts->findByEmail($email);

        SendPasswordResetMail::dispatch($user?->getKey() === null ? null : (string) $user->getKey(), (string) $request->attributes->get('request_id'));

        $this->events->log('auth.password_reset.requested', $request, $user?->getKey() === null ? null : (string) $user->getKey());
    }
}
