<?php

use Tests\Stack\Stack;

// ISO-43 through Nginx and PHP-FPM with real logins: requests of users of company A and company B alternate on
// reused FPM workers (8 children), with requests that end in an exception in between. No response may ever show the
// other company, and anonymous requests in between see nothing.

pest()->group('g05', 'g03');

function seedPasswordForCycle(): string
{
    return (string) getenv('SEED_USER_PASSWORD');
}

test('ISO-43: alternating users of A and B on reused PHP-FPM workers, an exception in between, no leak', function (string $scheme): void {
    Stack::resetLimiter();
    $a = Stack::client($scheme);
    $b = Stack::client($scheme);
    $anonymous = Stack::client($scheme);
    $a->login('owner.a@example.test', seedPasswordForCycle());
    $b->login('owner.b@example.test', seedPasswordForCycle());

    $companyA = $a->get('/api/v1/auth/me')->json()['data']['company']['id'];
    $companyB = $b->get('/api/v1/auth/me')->json()['data']['company']['id'];
    expect($companyA)->not->toBe($companyB);

    $exceptions = 0;
    $requests = 0;
    foreach (range(1, 40) as $round) {
        $me = $a->get('/api/v1/auth/me');
        expect($me->status)->toBe(200)->and($me->json()['data']['company']['id'])->toBe($companyA)->and($me->json()['data']['user']['email'])->toBe('owner.a@example.test');

        // An anonymous request lands on a worker that just served company A
        expect($anonymous->get('/api/v1/auth/me')->status)->toBe(401);

        $me = $b->get('/api/v1/auth/me');
        expect($me->status)->toBe(200)->and($me->json()['data']['company']['id'])->toBe($companyB)->and($me->json()['data']['user']['email'])->toBe('owner.b@example.test');

        // An exception inside the tenant context: validation fails after the `tenant` middleware set the company
        // (a 500 inside the tenant is provoked in process, ActiveCompanyTest and TenantMiddlewareTest: no route of
        // the running stack can fail with a 500 on demand, and none should)
        if ($round % 8 === 0) {
            $failed = ($round % 16 === 0 ? $a : $b)->request('PATCH', '/api/v1/auth/me', ['name' => ['not', 'a', 'string']]);
            expect($failed->status)->toBe(422)->and($failed->code())->toBe('validation_failed');
            $exceptions++;
        }
        $requests += 3;
    }

    // After all the exceptions both sessions still answer as their own company
    expect($exceptions)->toBe(5)
        ->and($a->get('/api/v1/auth/me')->json()['data']['company']['id'])->toBe($companyA)
        ->and($b->get('/api/v1/auth/me')->json()['data']['company']['id'])->toBe($companyB);
    fwrite(STDERR, "\n[ISO-43] $requests alternating requests and $exceptions exceptions over $scheme: no cross-company response\n");
})->with(fn () => array_keys(Stack::urls()));
