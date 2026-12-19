<?php

use App\Support\Logging\RedactSensitiveContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Monolog\Level;
use Monolog\LogRecord;
use Tests\Support\Browser;
use Tests\Support\ResetValkey;
use Tests\Support\Tenants;

// BR-SEC-04: authentication events are structured JSON logs with request_id, user_id, company_id and IP, never
// an e-mail, password, token, cookie or session id. Nothing goes to audit_logs.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->stream = tempnam(sys_get_temp_dir(), 'sf-auth-log-');
    config(['logging.default' => 'json', 'logging.channels.json.handler_with.stream' => $this->stream]);
    $this->tenant = Tenants::create('Empresa Log');
    $this->email = $this->tenant->owner->email;
});

afterEach(function (): void {
    @unlink($this->stream);
});

/** @return list<array<string, mixed>> */
function logLines(string $stream): array
{
    return array_map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), array_values(array_filter(explode("\n", (string) file_get_contents($stream)))));
}

test('login, logout, password change and reset request produce events with ids and no secrets', function (): void {
    Queue::fake();
    $browser = new Browser($this);
    $secrets = ['fictitious-password-123', 'wrong-password-123456', 'a long and unusual passphrase 42', $this->email];

    $browser->csrf();
    $failed = $browser->post('/api/v1/auth/login', ['email' => $this->email, 'password' => 'wrong-password-123456'], ['X-Request-Id' => 'req-fail-1']);
    $login = $browser->post('/api/v1/auth/login', ['email' => $this->email, 'password' => 'fictitious-password-123', 'remember' => true], ['X-Request-Id' => 'req-login-1']);
    $secrets[] = $browser->sessionId();
    $secrets[] = (string) $browser->cookie('serviceflow_remember');
    $secrets[] = rawurldecode((string) $browser->cookie('XSRF-TOKEN'));
    $browser->put('/api/v1/auth/me/password', ['current_password' => 'fictitious-password-123', 'password' => 'a long and unusual passphrase 42'], ['X-Request-Id' => 'req-change-1']);
    $browser->post('/api/v1/auth/logout', [], ['X-Request-Id' => 'req-logout-1']);
    $browser->csrf();
    $browser->post('/api/v1/auth/forgot-password', ['email' => $this->email], ['X-Request-Id' => 'req-forgot-1']);

    $events = collect(logLines($this->stream))->keyBy(fn ($line) => $line['request_id'] ?? '');

    expect($failed->getStatusCode())->toBe(422)->and($login->getStatusCode())->toBe(200);

    $fail = $events['req-fail-1'];
    expect($fail['message'])->toBe('auth.login.failed')
        ->and($fail['context'])->toMatchArray(['reason' => 'wrong_password', 'user_id' => (string) $this->tenant->owner->getKey()])
        ->and($fail['context'])->toHaveKey('ip');

    $ok = $events['req-login-1'];
    expect($ok['message'])->toBe('auth.login.succeeded')
        ->and($ok['context'])->toMatchArray(['user_id' => (string) $this->tenant->owner->getKey(), 'company_id' => $this->tenant->id(), 'remember' => true])
        ->and($ok['level'])->toBe('info');

    expect($events['req-change-1']['message'])->toBe('auth.password.changed')
        ->and($events['req-logout-1']['message'])->toBe('auth.logout')
        ->and($events['req-forgot-1']['message'])->toBe('auth.password_reset.requested');

    // Nothing sensitive anywhere in the stream
    $raw = (string) file_get_contents($this->stream);
    foreach ($secrets as $secret) {
        expect($raw)->not->toContain((string) $secret);
    }
});

test('rate limited requests are logged with the limiter name only', function (): void {
    config(['serviceflow.rate_limits.login_per_email_ip_per_minute' => 1]);
    $browser = new Browser($this);
    $browser->csrf();
    $browser->post('/api/v1/auth/login', ['email' => $this->email, 'password' => 'wrong-password-123456']);
    $browser->post('/api/v1/auth/login', ['email' => $this->email, 'password' => 'wrong-password-123456'], ['X-Request-Id' => 'req-limited-1'])->assertStatus(429);

    $line = collect(logLines($this->stream))->firstWhere('request_id', 'req-limited-1');

    expect($line['message'])->toBe('auth.rate_limited')->and($line['context'])->toMatchArray(['limiter' => 'login'])
        ->and((string) file_get_contents($this->stream))->not->toContain($this->email);
});

test('a session ended by a password change elsewhere is logged as session_revoked', function (): void {
    $a = new Browser($this);
    $b = new Browser($this);
    $a->login($this->email, 'fictitious-password-123');
    $b->login($this->email, 'fictitious-password-123');
    $a->put('/api/v1/auth/me/password', ['current_password' => 'fictitious-password-123', 'password' => 'a long and unusual passphrase 42'])->assertNoContent();

    $b->get('/api/v1/auth/me', ['X-Request-Id' => 'req-revoked-1'])->assertUnauthorized()->assertJsonPath('code', 'session_revoked');

    $line = collect(logLines($this->stream))->firstWhere('request_id', 'req-revoked-1');
    expect($line['message'])->toBe('auth.session.ended')->and($line['context'])->toMatchArray(['reason' => 'session_revoked']);
});

test('no authentication event reaches audit_logs', function (): void {
    $browser = new Browser($this);
    $browser->login($this->email, 'fictitious-password-123');
    $browser->post('/api/v1/auth/logout');
    $browser->login($this->email, 'wrong-password-123456');

    expect(DB::connection('maintenance')->table('audit_logs')->count())->toBe(0);
});

test('the log processor redacts sensitive keys at any depth', function (): void {
    $record = new LogRecord(new DateTimeImmutable, 'test', Level::Info, 'x', [
        'password' => 'p', 'nested' => ['token' => 't', 'ok' => 'visible', 'deeper' => ['Authorization' => 'Bearer x']], 'cookie' => 'c', 'user_id' => 'u1', 'email' => 'a@b.c',
    ]);

    $context = (new RedactSensitiveContext)($record)->context;

    expect($context)->toBe([
        'password' => '[redacted]', 'nested' => ['token' => '[redacted]', 'ok' => 'visible', 'deeper' => ['Authorization' => '[redacted]']],
        'cookie' => '[redacted]', 'user_id' => 'u1', 'email' => '[redacted]',
    ]);
});
