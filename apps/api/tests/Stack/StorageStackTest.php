<?php

use GuzzleHttp\Client;
use Psr\Http\Message\ResponseInterface;
use Tests\Stack\StackStorage;

// Proof against the running stack, from outside the containers: the browser's view of the storage. The presigned URL
// is signed for the PUBLIC host (localhost:8334, the published port of the storage container) and used there, with the
// Origin of the app. Run by `make verify-storage`. The in container proof of the same criteria is tests/Feature/Files.

pest()->group('storage');

afterAll(fn () => StackStorage::cleanup());

const TEN = 10 * 1024 * 1024;

function http(): Client
{
    return new Client(['http_errors' => false, 'timeout' => 60]);
}

/** @param array<string, string> $headers */
function putTo(string $url, string $body, array $headers): ResponseInterface
{
    return http()->request('PUT', $url, ['headers' => $headers + ['Origin' => 'http://localhost:8088'], 'body' => $body]);
}

function errorCode(ResponseInterface $response): string
{
    preg_match('#<Code>([^<]+)</Code>#', (string) $response->getBody(), $m);

    return $m[1] ?? '';
}

test('the public endpoint is the published port, not the container address', function (): void {
    expect(StackStorage::publicEndpoint())->toBe('http://localhost:8334')
        ->and(getenv('AWS_ENDPOINT'))->toBe('http://localhost:8334');
    expect(http()->request('GET', StackStorage::publicEndpoint().'/status')->getStatusCode())->toBe(200);
});

test('Proof over the public host: the correct PUT passes; 11 MB, another type and a missing header are refused', function (): void {
    $key = 'tests/stack-'.StackStorage::uuid();
    $signed = StackStorage::signer()->sign($key, 'application/pdf', TEN, 600);
    $client = StackStorage::client();
    $exists = fn (): bool => $client->doesObjectExistV2(StackStorage::bucket(), $key);
    $report = [];

    $tooBig = putTo($signed->url, str_repeat('p', TEN + 1024 * 1024), ['Content-Type' => 'application/pdf']);
    $report['11 MB for 10 MB signed'] = $tooBig->getStatusCode().' '.errorCode($tooBig);
    expect($tooBig->getStatusCode())->toBe(403)->and(errorCode($tooBig))->toBe('SignatureDoesNotMatch')->and($exists())->toBeFalse();

    $wrongType = putTo($signed->url, str_repeat('p', TEN), ['Content-Type' => 'text/html']);
    $report['Content-Type text/html'] = $wrongType->getStatusCode().' '.errorCode($wrongType);
    expect($wrongType->getStatusCode())->toBe(403)->and($exists())->toBeFalse();

    $missing = putTo($signed->url, str_repeat('p', TEN), ['Content-Type' => '']);
    $report['no Content-Type'] = $missing->getStatusCode().' '.errorCode($missing);
    expect($missing->getStatusCode())->toBe(403)->and($exists())->toBeFalse();

    $good = putTo($signed->url, str_repeat('p', TEN), ['Content-Type' => 'application/pdf']);
    $report['10 MB, signed type'] = (string) $good->getStatusCode();
    expect($good->getStatusCode())->toBe(200)->and($exists())->toBeTrue();
    StackStorage::put($key, 'x', 'text/plain');

    fwrite(STDERR, "\n[stack] ".json_encode($report)."\n");
});

test('Proof over the public host: HEAD, Range, DELETE, path style, private bucket', function (): void {
    $key = 'tests/stack-'.StackStorage::uuid();
    StackStorage::put($key, '%PDF-1.7 '.str_repeat('z', 100), 'application/pdf');
    $client = StackStorage::client();

    $head = $client->headObject(['Bucket' => StackStorage::bucket(), 'Key' => $key]);
    expect((int) $head['ContentLength'])->toBe(109)->and($head['ContentType'])->toBe('application/pdf');

    $range = $client->getObject(['Bucket' => StackStorage::bucket(), 'Key' => $key, 'Range' => 'bytes=0-4']);
    expect($range['@metadata']['statusCode'])->toBe(206)->and((string) $range['Body'])->toBe('%PDF-')
        ->and($range['@metadata']['effectiveUri'])->toStartWith('http://localhost:8334/'.StackStorage::bucket().'/tests/');

    $path = StackStorage::publicEndpoint().'/'.StackStorage::bucket().'/'.$key;
    expect(http()->request('GET', $path)->getStatusCode())->toBe(403)
        ->and(http()->request('HEAD', $path)->getStatusCode())->toBe(403)
        ->and(http()->request('DELETE', $path)->getStatusCode())->toBe(403);

    $client->deleteObject(['Bucket' => StackStorage::bucket(), 'Key' => $key]);
    expect($client->doesObjectExistV2(StackStorage::bucket(), $key))->toBeFalse();
});

test('CORS preflight (real OPTIONS) from the app origins, nothing else', function (): void {
    $url = StackStorage::publicEndpoint().'/'.StackStorage::bucket().'/tests/preflight';
    $options = fn (string $origin, string $method, string $headers = 'content-type') => http()->request('OPTIONS', $url, ['headers' => [
        'Origin' => $origin, 'Access-Control-Request-Method' => $method, 'Access-Control-Request-Headers' => $headers,
    ]]);

    foreach (['http://localhost:8088', 'https://localhost:8443'] as $origin) {
        $ok = $options($origin, 'PUT');
        expect($ok->getStatusCode())->toBe(200)
            ->and($ok->getHeaderLine('Access-Control-Allow-Origin'))->toBe($origin)
            ->and($ok->getHeaderLine('Access-Control-Allow-Methods'))->toBe('PUT')
            ->and(strtolower($ok->getHeaderLine('Access-Control-Allow-Headers')))->toBe('content-type');
    }
    expect($options('http://evil.example', 'PUT')->getStatusCode())->toBe(403)
        ->and($options('http://localhost:8088', 'DELETE')->getHeaderLine('Access-Control-Allow-Methods'))->toBe('')
        ->and($options('http://localhost:8088', 'PUT', 'x-amz-acl')->getHeaderLine('Access-Control-Allow-Headers'))->not->toContain('x-amz-acl');

    // The answer to the real PUT carries the CORS header too, so the page can read the status
    $key = 'tests/stack-'.StackStorage::uuid();
    $signed = StackStorage::signer()->sign($key, 'image/png', 16, 600);
    StackStorage::put($key, 'x', 'text/plain');
    $put = putTo($signed->url, str_repeat('n', 16), ['Content-Type' => 'image/png']);
    expect($put->getStatusCode())->toBe(200)->and($put->getHeaderLine('Access-Control-Allow-Origin'))->toBe('http://localhost:8088');
});
