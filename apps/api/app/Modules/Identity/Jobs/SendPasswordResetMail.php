<?php

namespace App\Modules\Identity\Jobs;

use App\Modules\Identity\Mail\PasswordResetMail;
use App\Modules\Identity\Models\User;
use App\Support\Queue\UsesQueueProfile;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Throwable;

/**
 * Sends the password reset e-mail. A "no tenant" job (the account is global, BR-USR-08, multi-tenancy.md 5.2): the
 * payload is a user id and the request id only, and it reads `users` and `password_reset_tokens` only. The token is
 * created here in the worker, so it is in no payload and no log; it exists in the e-mail only.
 * Idempotent by state: creating a token replaces the previous one, so a retry sends one valid link.
 * With no account (user id null) it does nothing, which keeps the HTTP side identical for any e-mail (BR-USR-08).
 */
class SendPasswordResetMail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, UsesQueueProfile;

    public function __construct(public readonly ?string $userId, public readonly ?string $requestId = null)
    {
        $this->applyQueueProfile();
    }

    public function handle(): void
    {
        $user = $this->userId === null ? null : User::query()->find($this->userId);

        if ($user === null) {
            return;
        }

        $token = Password::broker()->createToken($user);
        $link = rtrim((string) config('app.url'), '/').'/reset-password/'.$token.'?email='.rawurlencode($user->email);

        Mail::to($user->email)->send(new PasswordResetMail($link, (int) config('auth.passwords.users.expire')));
    }

    public function failed(Throwable $exception): void
    {
        // Class only: the message of a mail transport can echo the recipient or the link.
        Log::warning('notifications.password_reset_mail_failed', ['exception' => $exception::class, 'request_id' => $this->requestId]);
    }

    protected function profileQueue(): string
    {
        return 'notifications';
    }
}
