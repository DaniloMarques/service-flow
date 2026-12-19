<?php

use App\Modules\Identity\Jobs\SendPasswordResetMail;
use App\Modules\Identity\Models\CompanyUser;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Browser;
use Tests\Support\CountingHashManager;
use Tests\Support\ResetValkey;
use Tests\Support\Tenants;

// BR-USR-08: login and password recovery do not reveal whether an e-mail has an account. Same status, same body,
// same headers, and the same work (one password verification, one queued job) for every case.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->tenant = Tenants::create('Empresa Enumeracao');
    $this->email = $this->tenant->owner->email;
    $this->browser = new Browser($this);
    $this->browser->csrf();
});

/** @return array<string, mixed> response with only what a client could use to tell cases apart */
function observable($response): array
{
    $body = $response->json() ?? [];
    unset($body['request_id']);

    return [
        'status' => $response->getStatusCode(),
        'body' => $body,
        'content_type' => $response->headers->get('Content-Type'),
        'cookies' => collect($response->baseResponse->headers->getCookies())->map->getName()->sort()->values()->all(),
    ];
}

test('login does one password verification for a wrong password, an unknown e-mail and an account without a link', function (): void {
    $other = Tenants::create('Sem vinculo');
    $other->run(fn () => CompanyUser::query()->where('user_id', $other->owner->getKey())->update(['status' => 'inactive', 'deactivated_at' => now()]));

    foreach ([[$this->email, 'wrong-password-123456'], ['ghost@example.test', 'wrong-password-123456'], [$other->owner->email, 'fictitious-password-123']] as [$email, $password]) {
        CountingHashManager::install();

        $this->browser->post('/api/v1/auth/login', ['email' => $email, 'password' => $password])->assertStatus(422);

        expect(CountingHashManager::$checks)->toBe(1, $email);
    }
});

test('forgot-password answers the same for an existing and an unknown e-mail, and queues the same job', function (): void {
    Queue::fake();

    $existing = $this->browser->post('/api/v1/auth/forgot-password', ['email' => $this->email]);
    $unknown = $this->browser->post('/api/v1/auth/forgot-password', ['email' => 'ghost.account@example.test']);

    expect(observable($existing))->toBe(observable($unknown))
        ->and($existing->getStatusCode())->toBe(202)
        ->and($existing->json())->toMatchArray(['data' => ['status' => 'accepted']]);

    Queue::assertPushed(SendPasswordResetMail::class, 2);
    $jobs = Queue::pushed(SendPasswordResetMail::class);
    // No e-mail and no token travel in the payload: a user id (or null) and the request id
    foreach ($jobs as $job) {
        expect(array_keys(get_object_vars($job)))->not->toContain('email', 'token')
            ->and($job->queue)->toBe('notifications');
    }
    expect($jobs[0]->userId)->toBe((string) $this->tenant->owner->getKey())->and($jobs[1]->userId)->toBeNull();
});

test('forgot-password for an unknown e-mail sends nothing and creates no token', function (): void {
    $this->browser->post('/api/v1/auth/forgot-password', ['email' => 'ghost.account@example.test'])->assertStatus(202);

    (new SendPasswordResetMail(null))->handle();

    expect(DB::table('password_reset_tokens')->count())->toBe(0);
});

test('reset-password: unknown e-mail, wrong token, used token and expired token are one and the same 422', function (): void {
    Queue::fake();
    $this->browser->post('/api/v1/auth/forgot-password', ['email' => $this->email])->assertStatus(202);

    $token = Password::broker()->createToken($this->tenant->owner);
    $password = 'a long and unusual passphrase 42';

    $cases = [
        'unknown e-mail' => ['token' => $token, 'email' => 'ghost@example.test'],
        'wrong token' => ['token' => str_repeat('z', 40), 'email' => $this->email],
    ];
    $observed = [];
    foreach ($cases as $name => $credentials) {
        $observed[$name] = observable($this->browser->post('/api/v1/auth/reset-password', [...$credentials, 'password' => $password]));
    }

    // used token: reset once, then reuse
    $this->browser->post('/api/v1/auth/reset-password', ['token' => $token, 'email' => $this->email, 'password' => $password])->assertNoContent();
    $observed['used token'] = observable($this->browser->post('/api/v1/auth/reset-password', ['token' => $token, 'email' => $this->email, 'password' => 'another unusual passphrase 43']));

    // expired token (more than 60 minutes)
    $expired = Password::broker()->createToken($this->tenant->owner);
    $this->travel(61)->minutes();
    $observed['expired token'] = observable($this->browser->post('/api/v1/auth/reset-password', ['token' => $expired, 'email' => $this->email, 'password' => 'yet another unusual passphrase 44']));
    $this->travelBack();

    foreach ($observed as $name => $one) {
        expect($one['status'])->toBe(422, $name)
            ->and($one['body']['code'])->toBe('reset_token_invalid', $name);
        expect($one)->toBe($observed['unknown e-mail'], $name);
    }
});
