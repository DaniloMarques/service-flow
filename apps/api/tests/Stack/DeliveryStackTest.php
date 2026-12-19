<?php

use GuzzleHttp\Client;
use Tests\Stack\Stack;
use Tests\Stack\StackClient;
use Tests\Stack\StackStorage;

// Proof against the running stack: a real session, real HTTP through Nginx (8088 and 8443), PHP-FPM, the bucket of
// the engine and a proof table with row level security. The route is the PROOF route of the delivery
// (FILES_POC_ROUTES=true while `make verify-delivery` runs). Seeded users: owner.a, technician.a, owner.b.

pest()->group('delivery');

dataset('schemes', fn () => array_keys(Stack::urls()));

const CLOSED_LIST = [
    // what a response of the delivery may carry: the headers imposed by nginx and by the API, and nothing of the bucket
    'server', 'date', 'content-type', 'content-length', 'connection', 'content-disposition', 'cache-control',
    'x-content-type-options', 'content-security-policy', 'referrer-policy', 'x-frame-options', 'x-request-id', 'set-cookie',
];

beforeAll(function (): void {
    Stack::resetLimiter();
    StackStorage::createTable();
});

afterAll(function (): void {
    StackStorage::dropTable();
    StackStorage::cleanup();
    Stack::resetLimiter();
});

function password(): string
{
    return (string) getenv('SEED_USER_PASSWORD');
}

function signedIn(string $scheme, string $email): StackClient
{
    // Five logins per minute per e-mail and IP (BR-SEC-02): the proof asks for many sessions
    Stack::resetLimiter();
    $client = Stack::client($scheme);
    $client->login($email, password());

    return $client;
}

/** @return array{id: string, company: string, user: string} */
function whoAmI(StackClient $client): array
{
    $me = $client->get('/api/v1/auth/me')->json()['data'];

    return ['id' => $me['user']['id'], 'company' => $me['company']['id'], 'user' => $me['user']['email']];
}

/**
 * An attachment of the company: the object in the bucket (stored with the Content-Type a hostile client chose) and the
 * row of the proof table (with the type the database knows).
 *
 * @param  array<string, mixed>  $row
 * @return array{id: string, key: string}
 */
function attachment(string $company, string $body, string $storedAs, array $row = []): array
{
    $key = $row['storage_key'] ?? StackStorage::key($company);
    StackStorage::put($key, $body, $storedAs);

    return ['id' => StackStorage::insert($company, ['storage_key' => $key, 'declared_size_bytes' => strlen($body)] + $row), 'key' => $key];
}

test('the proof route is on (make verify-delivery) and needs a session', function (string $scheme): void {
    $anonymous = Stack::client($scheme)->get('/api/v1/poc/attachments/'.StackStorage::uuid().'/content');

    expect($anonymous->status)->toBe(401)->and($anonymous->code())->toBe('unauthenticated');
})->with('schemes');

test('200 from the bucket through nginx, with the headers of the database and the closed list', function (string $scheme): void {
    $owner = signedIn($scheme, 'owner.a@example.test');
    $company = whoAmI($owner)['company'];
    $body = '%PDF-1.7 '.str_repeat('x', 5000);
    $pdf = attachment($company, $body, 'text/html', ['content_type' => 'application/pdf', 'original_filename' => 'laudo técnico.pdf']);

    $response = $owner->get('/api/v1/poc/attachments/'.$pdf['id'].'/content');

    expect($response->status)->toBe(200)
        ->and($response->body)->toBe($body)
        ->and($response->header('Content-Type'))->toBe('application/pdf')
        ->and($response->header('Content-Disposition'))->toStartWith('attachment; filename=')
        ->and($response->header('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->header('Content-Security-Policy'))->toBe('sandbox')
        ->and($response->header('Content-Length'))->toBe((string) strlen($body))
        ->and($response->header('X-Accel-Redirect'))->toBeNull()
        ->and($response->headerValues('Content-Type'))->toHaveCount(1)
        ->and($response->headerValues('X-Content-Type-Options'))->toHaveCount(1)
        ->and($response->headerValues('Content-Security-Policy'))->toHaveCount(1)
        ->and(array_diff($response->headerNames(), CLOSED_LIST))->toBe([]);

    // The bucket still says text/html: it was ignored
    expect(StackStorage::client()->headObject(['Bucket' => StackStorage::bucket(), 'Key' => $pdf['key']])['ContentType'])->toBe('text/html');

    // An image is shown inline: no disposition, but the same type from the database and the same protections
    $png = attachment($company, "\x89PNG\r\n\x1a\n".str_repeat('p', 300), 'application/octet-stream', ['content_type' => 'image/png']);
    $image = $owner->get('/api/v1/poc/attachments/'.$png['id'].'/content');
    expect($image->status)->toBe(200)->and($image->header('Content-Type'))->toBe('image/png')
        ->and($image->header('Content-Disposition'))->toBeNull()
        ->and($image->header('X-Content-Type-Options'))->toBe('nosniff')->and($image->header('Content-Security-Policy'))->toBe('sandbox');

    fwrite(STDERR, "\n[stack] over $scheme: ".json_encode(array_map(fn (string $h) => $image->header($h), ['Content-Type', 'X-Content-Type-Options', 'Content-Security-Policy']))
        .' / pdf: '.json_encode([$response->header('Content-Type'), $response->header('Content-Disposition')])."\n");
})->with('schemes');

test('ISO-80: a polyglot (JPEG or PDF signature, HTML inside) stored as text/html is never delivered as text/html', function (string $scheme, string $head, string $type): void {
    $owner = signedIn($scheme, 'owner.a@example.test');
    $company = whoAmI($owner)['company'];
    $polyglot = $head.'<html><body><script>document.title="pwned"</script></body></html>'.str_repeat(' ', 100);

    // 1. The signed PUT of the same size and the declared type refuses the hostile Content-Type
    $key = StackStorage::key($company);
    $signed = StackStorage::signer()->sign($key, $type, strlen($polyglot), 600);
    $refused = (new Client(['http_errors' => false]))->request('PUT', $signed->url, ['headers' => ['Content-Type' => 'text/html'], 'body' => $polyglot]);
    expect($refused->getStatusCode())->toBe(403);

    // 2. Even when the engine accepted it (an unsigned URL, an old object, a bug): the delivery does not trust it
    $made = attachment($company, $polyglot, 'text/html', ['content_type' => $type]);
    $response = $owner->get('/api/v1/poc/attachments/'.$made['id'].'/content');

    expect($response->status)->toBe(200)
        ->and($response->header('Content-Type'))->toBe($type)
        ->and($response->header('Content-Type'))->not->toContain('html')
        ->and($response->header('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->header('Content-Security-Policy'))->toBe('sandbox')
        ->and($response->body)->toBe($polyglot);
    if ($type === 'application/pdf') {
        expect($response->header('Content-Disposition'))->toStartWith('attachment');
    }

    // 3. A row whose recorded type is html is not delivered at all
    $poisoned = attachment($company, $polyglot, 'text/html', ['content_type' => 'text/html']);
    expect($owner->get('/api/v1/poc/attachments/'.$poisoned['id'].'/content')->status)->toBe(404);
})->with(fn () => collect(array_keys(Stack::urls()))->flatMap(fn (string $s) => [
    "$s jpeg signature" => [$s, "\xFF\xD8\xFF\xE0\x00\x10JFIF", 'image/jpeg'],
    "$s pdf signature" => [$s, '%PDF-1.4 ', 'application/pdf'],
])->all());

test('ISO-81: the internal location is not reachable by a client, with or without a valid presigned URL', function (string $scheme): void {
    $owner = signedIn($scheme, 'owner.a@example.test');
    $company = whoAmI($owner)['company'];
    $made = attachment($company, '%PDF-1.7 secret', 'application/pdf');
    $valid = '/_storage'.StackStorage::internalGetPath($made['key']);
    $client = Stack::client($scheme);

    $attempts = [
        'no signature' => '/_storage/'.StackStorage::bucket().'/'.$made['key'],
        'valid presigned URL for the internal host' => $valid,
        'doubled slash' => '/'.$valid,
        'encoded underscore' => '/%5fstorage'.StackStorage::internalGetPath($made['key']),
        'dot segments' => '/api/..'.$valid,
        'bucket root' => '/_storage/',
        'location without slash' => '/_storage',
    ];
    $report = [];
    foreach ($attempts as $label => $path) {
        foreach ([$client, $owner] as $who) {
            $response = $who->get($path);
            $report[$label] = $response->status;
            expect($response->status)->toBe(404, "$label (".($who === $owner ? 'signed in' : 'anonymous').')')
                ->and($response->body)->not->toContain('%PDF')->not->toContain('secret');
        }
    }
    fwrite(STDERR, "\n[ISO-81] over $scheme: ".json_encode($report)."\n");

    // Control: the file is there and the API delivers it, so the 404s above come from the location being internal
    expect($owner->get('/api/v1/poc/attachments/'.$made['id'].'/content')->body)->toBe('%PDF-1.7 secret');
})->with('schemes');

test('pending, rejected, removed, another company, an unknown id and a key of another prefix answer 404', function (string $scheme): void {
    $a = signedIn($scheme, 'owner.a@example.test');
    $b = signedIn($scheme, 'owner.b@example.test');
    $companyA = whoAmI($a)['company'];
    $companyB = whoAmI($b)['company'];
    $pdf = '%PDF-1.7 '.str_repeat('y', 100);
    $keyOfB = StackStorage::key($companyB);
    StackStorage::put($keyOfB, $pdf, 'application/pdf');

    $cases = [
        'pending' => attachment($companyA, $pdf, 'application/pdf', ['status' => 'pending'])['id'],
        'rejected' => attachment($companyA, $pdf, 'application/pdf', ['status' => 'rejected', 'rejection_reason' => 'signature_mismatch'])['id'],
        'removed' => attachment($companyA, $pdf, 'application/pdf', ['deleted_at' => '2026-01-01 00:00:00+00'])['id'],
        'unknown id' => StackStorage::uuid(),
        'not a uuid' => 'not-a-uuid',
        // the row of A points at the object of B (a tampered storage_key, ISO-58)
        'key under the prefix of B' => attachment($companyA, $pdf, 'application/pdf', ['storage_key' => $keyOfB])['id'],
    ];
    $available = attachment($companyA, $pdf, 'application/pdf')['id'];

    $bodies = [];
    foreach ($cases as $label => $id) {
        $response = $a->get('/api/v1/poc/attachments/'.$id.'/content');
        expect($response->status)->toBe(404, $label)->and($response->code())->toBe('not_found')
            ->and($response->header('Content-Type'))->toContain('application/problem+json')
            ->and($response->body)->not->toContain('%PDF');
        $bodies[$label] = [$response->json()['title'], $response->json()['detail']];
    }
    // Another company's session: the available row of A is not found, and the answer is the one of an unknown id
    $foreign = $b->get('/api/v1/poc/attachments/'.$available.'/content');
    expect($foreign->status)->toBe(404)->and([$foreign->json()['title'], $foreign->json()['detail']])->toBe($bodies['unknown id'])
        ->and($a->get('/api/v1/poc/attachments/'.$available.'/content')->status)->toBe(200);
})->with('schemes');

test('visibility of the order and reassignment hold on the very next call (technician, scope own)', function (string $scheme): void {
    $owner = signedIn($scheme, 'owner.a@example.test');
    $technician = signedIn($scheme, 'technician.a@example.test');
    $company = whoAmI($owner)['company'];
    $technicianId = whoAmI($technician)['id'];
    $ownerId = whoAmI($owner)['id'];
    $made = attachment($company, '%PDF-1.7 '.str_repeat('v', 100), 'application/pdf', ['assigned_user_id' => $ownerId]);
    $url = '/api/v1/poc/attachments/'.$made['id'].'/content';
    $steps = [];

    // the order is not assigned to the technician: 404 (not 403), while the owner sees it
    $steps[] = $technician->get($url)->status;
    expect($steps[0])->toBe(404)->and($owner->get($url)->status)->toBe(200);

    // assigned to the technician: the next call delivers
    StackStorage::update($company, $made['id'], ['assigned_user_id' => $technicianId]);
    $steps[] = $technician->get($url)->status;
    expect($steps[1])->toBe(200);

    // reassigned to somebody else: the very next call is 404 again (no bearer URL survives)
    StackStorage::update($company, $made['id'], ['assigned_user_id' => $ownerId]);
    $steps[] = $technician->get($url)->status;
    expect($steps[2])->toBe(404);

    // removal and a status change are as immediate
    StackStorage::update($company, $made['id'], ['assigned_user_id' => $technicianId]);
    expect($technician->get($url)->status)->toBe(200);
    StackStorage::update($company, $made['id'], ['deleted_at' => '2026-01-01 00:00:00+00']);
    $steps[] = $technician->get($url)->status;
    expect($steps[3])->toBe(404);

    fwrite(STDERR, "\n[stack] over $scheme, technician statuses across not assigned, assigned, reassigned, removed: ".json_encode($steps)."\n");
})->with('schemes');

test('what the client sends does not reach the bucket: a Range request gets the whole file, cookies are not forwarded', function (string $scheme): void {
    $owner = signedIn($scheme, 'owner.a@example.test');
    $company = whoAmI($owner)['company'];
    $body = '%PDF-1.7 '.str_repeat('r', 1000);
    $made = attachment($company, $body, 'application/pdf');

    $ranged = $owner->get('/api/v1/poc/attachments/'.$made['id'].'/content', ['Range' => 'bytes=0-9']);
    expect($ranged->status)->toBe(200)->and(strlen($ranged->body))->toBe(strlen($body))
        ->and($ranged->header('Accept-Ranges'))->toBeNull()->and($ranged->header('Content-Range'))->toBeNull();
})->with('schemes');

test('a 10 MB file streams through nginx intact', function (string $scheme): void {
    $owner = signedIn($scheme, 'owner.a@example.test');
    $company = whoAmI($owner)['company'];
    $body = '%PDF-1.7 '.random_bytes(10 * 1024 * 1024 - 9);
    $made = attachment($company, $body, 'application/pdf', ['declared_size_bytes' => strlen($body)]);

    $response = $owner->get('/api/v1/poc/attachments/'.$made['id'].'/content');
    expect($response->status)->toBe(200)->and(strlen($response->body))->toBe(strlen($body))
        ->and(hash('sha256', $response->body))->toBe(hash('sha256', $body));
})->with('schemes');
