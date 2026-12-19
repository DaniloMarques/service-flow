<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Auth\AuthEvents;
use App\Modules\Identity\Auth\CookiePolicy;
use App\Modules\Identity\Auth\RememberTokens;
use App\Modules\Identity\Auth\SessionManager;
use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Own password change (BR-USR-07, US-TEN-11). Every remembered device is revoked and every other session stops
 * matching the new password fingerprint (it answers session_revoked on its next request). The session in use goes
 * on, with a new session id and CSRF token.
 */
final class ChangePassword
{
    public function __construct(
        private readonly RememberTokens $remembers,
        private readonly SessionManager $sessions,
        private readonly AuthEvents $events,
        private readonly CookiePolicy $cookies,
    ) {}

    public function handle(Request $request, User $user, string $currentPassword, string $newPassword): void
    {
        if (! Hash::check($currentPassword, $user->password)) {
            throw ValidationException::withMessages(['current_password' => ['current_password_invalid']]);
        }

        $user->forceFill(['password' => $newPassword, 'password_changed_at' => now(), 'remember_token' => null])->save();
        $this->remembers->revokeAll((string) $user->getKey());

        $this->sessions->refreshFingerprint($request, $user);
        $request->session()->regenerate(true);
        $request->session()->regenerateToken();
        $request->session()->put([SessionManager::REMEMBER_TOKEN_ID => null]);
        Cookie::queue($this->cookies->forgetRememberCookie());

        $this->events->log('auth.password.changed', $request, (string) $user->getKey(), $request->session()->get('active_company_id'));
    }
}
