<?php

use Tests\Stack\Stack;
use Tests\Stack\StackAccounts;

// Proof against the running containers: the scheduler beats every minute, the worker consumes the job that beats for it,
// GET /api/health/ready follows those marks, and the password reset e-mail travels API, queue, worker and Mailpit.

pest()->group('queues');

// Accounts registered through Stack::register() are deleted after each test, pass or fail
afterEach(fn () => StackAccounts::forgetRegistered());

function heartbeatKey(string $who): string
{
    return (string) getenv('REDIS_PREFIX').'heartbeat:'.$who;
}

function beat(string $who): ?int
{
    $value = Stack::valkey((int) getenv('REDIS_DB'))->get(heartbeatKey($who));

    return is_string($value) ? (int) $value : null;
}

/** Waits for a beat newer than $after; returns it. */
function nextBeat(string $who, ?int $after, int $timeout = 100): int
{
    $deadline = time() + $timeout;
    while (time() < $deadline) {
        $current = beat($who);
        if ($current !== null && ($after === null || $current > $after)) {
            return $current;
        }
        sleep(1);
    }

    throw new RuntimeException("No new $who heartbeat in $timeout s");
}

test('schedule:work beats every minute and the worker heartbeat follows (two consecutive beats, 60 s apart)', function (): void {
    $first = nextBeat('scheduler', null);
    $second = nextBeat('scheduler', $first);
    $workerFirst = nextBeat('worker', null);
    $workerSecond = nextBeat('worker', $workerFirst);

    expect($second - $first)->toBeBetween(58, 62)
        ->and($workerSecond - $workerFirst)->toBeBetween(58, 62);
    fwrite(STDERR, "\n[stack] scheduler beats at $first and $second (".($second - $first)." s); worker beats at $workerFirst and $workerSecond (".($workerSecond - $workerFirst)." s)\n");
});

test('ready is 200 with both marks and 503 within the heartbeat window when the worker mark is gone', function (): void {
    $client = Stack::client('http');
    nextBeat('worker', null);

    $ok = $client->get('/api/health/ready');
    expect($ok->status)->toBe(200)->and($ok->json()['data']['checks'])->toBe(['database' => 'ok', 'redis' => 'ok', 'worker' => 'ok', 'scheduler' => 'ok']);

    // The mark vanishes (what 3 minutes without a worker do): the very next call is 503 in the problem format
    Stack::valkey((int) getenv('REDIS_DB'))->del(heartbeatKey('worker'));
    $down = $client->get('/api/health/ready');
    expect($down->status)->toBe(503)->and($down->code())->toBe('service_unavailable')
        ->and($down->header('Content-Type'))->toContain('application/problem+json')
        ->and($down->body)->not->toContain('worker');

    // The next beat of the real worker heals it (within a minute)
    $deadline = time() + 100;
    do {
        sleep(2);
        $healed = $client->get('/api/health/ready')->status === 200;
    } while (! $healed && time() < $deadline);
    expect($healed)->toBeTrue();
    expect($client->get('/api/health/live')->status)->toBe(200);
});

/** @return array<string, mixed>|null the Mailpit message for a recipient */
function mailpitMessageFor(string $email, int $timeout = 40): ?array
{
    $base = 'http://localhost:'.(getenv('MAILPIT_UI_PORT') ?: '8026').'/api/v1';
    $deadline = time() + $timeout;
    while (time() < $deadline) {
        $list = json_decode((string) @file_get_contents($base.'/messages?limit=50'), true);
        foreach ($list['messages'] ?? [] as $message) {
            foreach ($message['To'] ?? [] as $to) {
                if (strcasecmp($to['Address'], $email) === 0) {
                    return json_decode((string) file_get_contents($base.'/message/'.$message['ID']), true);
                }
            }
        }
        sleep(1);
    }

    return null;
}

test('forgot-password: API, queue, real worker and Mailpit, then reset with the link and sign in again', function (): void {
    Stack::resetLimiter();
    $client = Stack::client('http');
    $account = Stack::register($client, 'reset');
    $client->post('/api/v1/auth/logout');

    $client->csrf();
    $accepted = $client->post('/api/v1/auth/forgot-password', ['email' => $account['email']]);
    $unknown = $client->post('/api/v1/auth/forgot-password', ['email' => Stack::email('ghost')]);
    expect($accepted->status)->toBe(202)->and($unknown->status)->toBe(202)
        ->and($accepted->json())->toBe($unknown->json());

    $message = mailpitMessageFor($account['email']);
    expect($message)->not->toBeNull('the reset e-mail reached Mailpit through the worker');

    $text = $message['Text'];
    expect(preg_match('#/reset-password/([^?\s]+)\?email=(\S+)#', $text, $parts))->toBe(1);
    [, $token, $emailInLink] = $parts;
    expect(rawurldecode($emailInLink))->toBe($account['email'])
        ->and($message['Subject'])->toContain('Redefinição');

    $newPassword = Stack::password().' new';
    $reset = $client->post('/api/v1/auth/reset-password', ['token' => $token, 'email' => $account['email'], 'password' => $newPassword]);
    expect($reset->status)->toBe(204);
    expect($client->post('/api/v1/auth/reset-password', ['token' => $token, 'email' => $account['email'], 'password' => $newPassword.'2'])->code())->toBe('reset_token_invalid');
    expect($client->login($account['email'], $account['password'])->status)->toBe(422);
    expect($client->login($account['email'], $newPassword)->status)->toBe(200);

    // housekeeping: the message is removed from Mailpit
    $base = 'http://localhost:'.(getenv('MAILPIT_UI_PORT') ?: '8026').'/api/v1/messages';
    $context = stream_context_create(['http' => ['method' => 'DELETE', 'header' => "Content-Type: application/json\r\n", 'content' => json_encode(['IDs' => [$message['ID']]])]]);
    @file_get_contents($base, false, $context);
});

test('login timing: an unknown e-mail costs about as much as a wrong password (one real password verification)', function (): void {
    Stack::resetLimiter();
    $client = Stack::client('http');
    $known = Stack::register($client, 'timing');
    $client->post('/api/v1/auth/logout');

    $samples = ['wrong' => [], 'unknown' => []];
    foreach (range(1, 4) as $i) {
        $client->csrf();
        $samples['wrong'][] = $client->post('/api/v1/auth/login', ['email' => $known['email'], 'password' => 'not the password at all'])->seconds;
        $samples['unknown'][] = $client->post('/api/v1/auth/login', ['email' => Stack::email('nobody'), 'password' => 'not the password at all'])->seconds;
        Stack::resetLimiter();
    }
    $median = function (array $values): float {
        sort($values);

        return $values[(int) floor(count($values) / 2)];
    };
    $wrong = $median($samples['wrong']);
    $unknown = $median($samples['unknown']);

    fwrite(STDERR, sprintf("\n[BR-USR-08] median login time: wrong password %.0f ms, unknown e-mail %.0f ms (ratio %.2f)\n", $wrong * 1000, $unknown * 1000, $unknown / $wrong));
    expect($unknown / $wrong)->toBeBetween(0.6, 1.6);
});
