<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Auth\AccountDirectory;
use App\Modules\Identity\Auth\AuthEvents;
use App\Modules\Identity\Auth\RememberTokens;
use App\Modules\Identity\Models\User;
use App\Support\Http\ProblemException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;

/**
 * Reset with the e-mailed token (FLW-02): valid for 1 h and single use (BR-SEC-12). Unknown e-mail, wrong, expired
 * and used tokens are one and the same 422 reset_token_invalid (BR-USR-08). On success the password hash changes,
 * so every session stops matching its fingerprint, and all remembered devices are revoked. No session is opened.
 */
final class ResetPassword
{
    public function __construct(private readonly RememberTokens $remembers, private readonly AuthEvents $events) {}

    public function handle(Request $request, string $email, string $token, string $password): void
    {
        $userId = null;

        $status = Password::broker()->reset(
            ['email' => AccountDirectory::normalizeEmail($email), 'token' => $token, 'password' => $password],
            function (User $user, string $newPassword) use (&$userId): void {
                $user->forceFill(['password' => $newPassword, 'password_changed_at' => now(), 'remember_token' => null])->save();
                $this->remembers->revokeAll((string) $user->getKey());
                $userId = (string) $user->getKey();
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            $this->events->log('auth.password_reset.failed', $request);

            throw new ProblemException('reset_token_invalid');
        }

        $this->events->log('auth.password_reset.completed', $request, $userId);
    }
}
