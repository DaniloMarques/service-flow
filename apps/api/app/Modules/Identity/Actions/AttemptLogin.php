<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Auth\AccountDirectory;
use App\Modules\Identity\Auth\AuthEvents;
use App\Modules\Identity\Auth\LoginThrottle;
use App\Modules\Identity\Auth\SessionManager;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\TenantCache;
use App\Support\Http\ProblemException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Sign in with e-mail and password (BR-USR-08). Wrong password, unknown e-mail and an account without an
 * active link all end in the same 422 invalid_credentials, and all of them pay for one password verification (a
 * fictitious hash when the account does not exist) so the response time does not reveal which one it was.
 */
final class AttemptLogin
{
    private static ?string $decoyHash = null;

    public function __construct(
        private readonly AccountDirectory $accounts,
        private readonly LoginThrottle $throttle,
        private readonly SessionManager $sessions,
        private readonly AuthEvents $events,
        private readonly TenantCache $cache,
    ) {}

    public function handle(Request $request, string $email, string $password, bool $remember): User
    {
        $user = $this->accounts->findByEmail($email);

        $passwordMatches = Hash::check($password, $user !== null ? $user->password : $this->decoyHash());
        $companyId = $user !== null && $passwordMatches ? $this->accounts->defaultCompanyId($user) : null;

        if ($user === null || ! $passwordMatches || $companyId === null) {
            $this->throttle->failed($email, (string) $request->ip());
            $this->events->log('auth.login.failed', $request, $user?->getKey(), null, [
                'reason' => $user === null ? 'unknown_account' : ($passwordMatches ? 'no_active_link' : 'wrong_password'),
            ]);

            throw new ProblemException('invalid_credentials');
        }

        if (Hash::needsRehash($user->password)) {
            $user->forceFill(['password' => $password]);
        }

        $user->forceFill(['last_login_at' => now()])->save();
        $this->throttle->succeeded($email, (string) $request->ip());
        $this->sessions->start($request, $user, $companyId, $remember);
        $this->events->log('auth.login.succeeded', $request, $user->getKey(), $companyId, ['remember' => $remember]);

        return $user;
    }

    /**
     * A hash with the parameters in force, made once and shared by every PHP-FPM process through the cache: a hash
     * made lazily inside each worker would make the first unknown e-mail of that worker twice as slow.
     */
    private function decoyHash(): string
    {
        $hash = self::$decoyHash ?? $this->cache->getGlobal(TenantCache::GLOBAL_DECOY_HASH);

        if (! is_string($hash) || Hash::needsRehash($hash)) {
            $hash = Hash::make(Str::random(40));
            $this->cache->putGlobalForever(TenantCache::GLOBAL_DECOY_HASH, $hash);
        }

        return self::$decoyHash = $hash;
    }
}
