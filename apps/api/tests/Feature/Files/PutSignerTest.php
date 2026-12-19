<?php

use App\Modules\Files\Storage\PutSigner;
use Tests\Support\Files\StorageProbe;

// Signed upload against the REAL storage engine (compose service "storage", SeaweedFS), not a mock:
// the presigned PUT signs content-type and content-length, the engine refuses what was not signed, and the rest of
// the operations the application needs (HEAD, Range, DELETE, CORS, path style, public host) work.

afterEach(fn () => StorageProbe::cleanup());

const TEN_MB = 10 * 1024 * 1024;

/** @return array{string, int} the X-Amz-SignedHeaders of a URL, and nothing else of it */
function signedHeadersOf(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return [(string) $query['X-Amz-SignedHeaders'], (int) $query['X-Amz-Expires']];
}

test('the URL signs host, content-type and content-length; the stock SDK signs only the host', function (): void {
    $upload = StorageProbe::store()->presignPut(StorageProbe::key(), 'image/jpeg', 1024);
    [$signed, $expires] = signedHeadersOf($upload->url);

    $stock = StorageProbe::client()->createPresignedRequest(
        StorageProbe::client()->getCommand('PutObject', ['Bucket' => StorageProbe::bucket(), 'Key' => StorageProbe::key(), 'ContentType' => 'image/jpeg', 'ContentLength' => 1024]),
        '+10 minutes',
    );
    [$stockSigned] = signedHeadersOf((string) $stock->getUri());

    expect($signed)->toBe('content-length;content-type;host')
        ->and($stockSigned)->toBe('host')
        ->and($expires)->toBe(600)
        ->and($upload->url)->toStartWith('http://localhost:8334/'.StorageProbe::bucket().'/tests/')
        ->and($upload->headers())->toBe(['Content-Type' => 'image/jpeg'])
        ->and($upload->url)->not->toContain('serviceflow-dev');
});

test('a PUT with the signed type and length is accepted, HEAD and Range see it', function (): void {
    $key = StorageProbe::key();
    $body = "\xFF\xD8\xFF\xE0".str_repeat('a', 1020);
    $upload = StorageProbe::store()->presignPut($key, 'image/jpeg', strlen($body));

    expect(StorageProbe::put($upload->url, $body, 'image/jpeg'))->toBe(['status' => 200, 'code' => '']);

    $head = StorageProbe::store()->head($key);
    expect($head?->size)->toBe(1024)
        ->and($head?->contentType)->toBe('image/jpeg')
        ->and(bin2hex(StorageProbe::store()->firstBytes($key, 4)))->toBe('ffd8ffe0');
});

test('exactly 10 MB signed and sent is accepted; 11 MB sent to a URL signed for 10 MB is refused', function (): void {
    $key = StorageProbe::key();
    $upload = StorageProbe::store()->presignPut($key, 'application/pdf', TEN_MB);

    $tooBig = StorageProbe::put($upload->url, str_repeat('p', TEN_MB + 1024 * 1024), 'application/pdf');
    expect($tooBig['status'])->toBe(403)->and($tooBig['code'])->toBe('SignatureDoesNotMatch')
        ->and(StorageProbe::store()->head($key))->toBeNull();

    expect(StorageProbe::put($upload->url, str_repeat('p', TEN_MB), 'application/pdf')['status'])->toBe(200)
        ->and(StorageProbe::store()->head($key)?->size)->toBe(TEN_MB);
});

test('a body smaller than the signed length is refused too', function (): void {
    $key = StorageProbe::key();
    $upload = StorageProbe::store()->presignPut($key, 'image/png', 2048);

    expect(StorageProbe::put($upload->url, str_repeat('x', 100), 'image/png')['status'])->toBe(403)
        ->and(StorageProbe::store()->head($key))->toBeNull();
});

test('another Content-Type than the signed one is refused', function (): void {
    $key = StorageProbe::key();
    $upload = StorageProbe::store()->presignPut($key, 'image/jpeg', 512);

    foreach (['text/html', 'image/png', 'IMAGE/JPEG', 'image/jpeg; charset=utf-8'] as $other) {
        $result = StorageProbe::put($upload->url, str_repeat('j', 512), $other);
        expect($result['status'])->toBe(403, $other)->and($result['code'])->toBe('SignatureDoesNotMatch');
    }
    expect(StorageProbe::store()->head($key))->toBeNull();
});

test('a missing Content-Type header and a missing Content-Length header (chunked) are refused', function (): void {
    $key = StorageProbe::key();
    $upload = StorageProbe::store()->presignPut($key, 'image/webp', 512);

    expect(StorageProbe::put($upload->url, str_repeat('w', 512), null)['status'])->toBe(403);

    $chunks = (function (): Generator {
        yield str_repeat('w', 256);
        yield str_repeat('w', 256);
    })();
    $sent = StorageProbe::put($upload->url, function () use ($chunks): string|false {
        if (! $chunks->valid()) {
            return false;
        }
        $chunk = $chunks->current();
        $chunks->next();

        return $chunk;
    }, 'image/webp');

    expect($sent['status'])->toBe(403)->and(StorageProbe::store()->head($key))->toBeNull();
});

test('Proof control: the stock SDK URL accepts the wrong type and 11 MB, which is why the own signer exists', function (): void {
    $key = StorageProbe::key();
    $stock = StorageProbe::client()->createPresignedRequest(
        StorageProbe::client()->getCommand('PutObject', ['Bucket' => StorageProbe::bucket(), 'Key' => $key, 'ContentType' => 'image/jpeg', 'ContentLength' => 1024]),
        '+10 minutes',
    );
    $url = str_replace(parse_url((string) config('filesystems.disks.s3.endpoint'), PHP_URL_HOST).':8333', 'localhost:8334', (string) $stock->getUri());

    expect(StorageProbe::put($url, str_repeat('h', TEN_MB + 1024 * 1024), 'text/html', hostHeader: 'storage:8333')['status'])->toBe(200)
        ->and(StorageProbe::store()->head($key)?->size)->toBe(TEN_MB + 1024 * 1024)
        ->and(StorageProbe::store()->head($key)?->contentType)->toBe('text/html');

    // and a request without Content-Type and without Content-Length (chunked) is accepted too: the refusals above come
    // from the signature, not from the HTTP framing
    $sent = false;
    $chunked = StorageProbe::put($url, function () use (&$sent): string|false {
        $chunk = $sent ? false : str_repeat('c', 300);
        $sent = true;

        return $chunk;
    }, null, hostHeader: 'storage:8333');
    expect($chunked['status'])->toBe(200);
});

test('a signed URL is bound to its key, to its expiry and to its signature', function (): void {
    $key = StorageProbe::key();
    $other = StorageProbe::key();
    $upload = StorageProbe::store()->presignPut($key, 'image/jpeg', 64);

    // another key under the same signature
    $moved = str_replace($key, $other, $upload->url);
    expect(StorageProbe::put($moved, str_repeat('k', 64), 'image/jpeg')['status'])->toBe(403);

    // altered signature
    $broken = preg_replace('/(X-Amz-Signature=)([0-9a-f])/', '${1}'.'0', $upload->url, 1);
    $broken = $broken === $upload->url ? str_replace('X-Amz-Signature=0', 'X-Amz-Signature=1', $upload->url) : $broken;
    expect(StorageProbe::put((string) $broken, str_repeat('k', 64), 'image/jpeg')['status'])->toBe(403);

    // expired: a one second URL, used after two seconds
    $signer = new PutSigner(
        (string) config('filesystems.disks.s3.key'), (string) config('filesystems.disks.s3.secret'),
        (string) config('filesystems.disks.s3.region'), StorageProbe::bucket(), (string) config('serviceflow.storage.public_endpoint'),
    );
    $short = $signer->sign($key, 'image/jpeg', 64, 1);
    sleep(2);
    $expired = StorageProbe::put($short->url, str_repeat('k', 64), 'image/jpeg');
    expect($expired['status'])->toBe(403)->and(StorageProbe::store()->head($key))->toBeNull();
});

test('the signature is made for the public host and fails for any other Host header', function (): void {
    $key = StorageProbe::key();
    $upload = StorageProbe::store()->presignPut($key, 'image/jpeg', 64);

    expect(parse_url($upload->url, PHP_URL_HOST))->toBe('localhost')->and(parse_url($upload->url, PHP_URL_PORT))->toBe(8334)
        ->and(parse_url((string) config('filesystems.disks.s3.endpoint'), PHP_URL_HOST))->toBe('storage');

    // The container address (storage:8333) is not what was signed
    expect(StorageProbe::put($upload->url, str_repeat('h', 64), 'image/jpeg', hostHeader: 'storage:8333')['status'])->toBe(403)
        ->and(StorageProbe::store()->head($key))->toBeNull();

    // The public host (what the browser sends) is accepted, although the call went to the container address
    expect(StorageProbe::put($upload->url, str_repeat('h', 64), 'image/jpeg')['status'])->toBe(200);
});

test('path style addressing, HEAD, Range and DELETE', function (): void {
    $key = StorageProbe::key();
    $body = '%PDF-1.7 '.str_repeat('z', 100);
    StorageProbe::putObject($key, $body, 'application/pdf');

    $store = StorageProbe::store();
    expect($store->head($key)?->size)->toBe(strlen($body))
        ->and($store->firstBytes($key, 5))->toBe('%PDF-')
        ->and($store->firstBytes($key, 16))->toBe(substr($body, 0, 16));

    // Range answers 206 and only the bytes asked for, at the path style address /bucket/key
    $range = StorageProbe::client()->getObject(['Bucket' => StorageProbe::bucket(), 'Key' => $key, 'Range' => 'bytes=0-3']);
    expect($range['@metadata']['statusCode'])->toBe(206)->and((string) $range['Body'])->toBe('%PDF')
        ->and($range['@metadata']['effectiveUri'])->toContain('/'.StorageProbe::bucket().'/'.$key);

    $store->delete($key);
    expect($store->head($key))->toBeNull()
        ->and($store->firstBytes($key, 5))->toBe('');
    $store->delete($key); // deleting what is gone is not an error
});

test('the bucket is private: anonymous reads and listings are refused', function (): void {
    $key = StorageProbe::key();
    StorageProbe::putObject($key, 'secret', 'text/plain');

    $path = '/'.StorageProbe::bucket().'/'.$key;
    expect(StorageProbe::raw('GET', $path)->getStatusCode())->toBe(403)
        ->and(StorageProbe::raw('HEAD', $path)->getStatusCode())->toBe(403)
        ->and(StorageProbe::raw('GET', '/'.StorageProbe::bucket().'/')->getStatusCode())->toBe(403)
        ->and(StorageProbe::raw('PUT', $path)->getStatusCode())->toBe(403)
        ->and(StorageProbe::raw('DELETE', $path)->getStatusCode())->toBe(403)
        ->and(StorageProbe::store()->head($key)?->size)->toBe(6);
});

test('CORS preflight (OPTIONS): PUT from the app origins only, no other method, no other origin', function (): void {
    $path = '/'.StorageProbe::bucket().'/tests/preflight';
    $preflight = fn (string $origin, string $method, string $headers = 'content-type') => StorageProbe::raw('OPTIONS', $path, [
        'Origin' => $origin,
        'Access-Control-Request-Method' => $method,
        'Access-Control-Request-Headers' => $headers,
    ]);

    foreach (['http://localhost:8088', 'https://localhost:8443'] as $origin) {
        $ok = $preflight($origin, 'PUT');
        expect($ok->getStatusCode())->toBe(200)
            ->and($ok->getHeaderLine('Access-Control-Allow-Origin'))->toBe($origin)
            ->and($ok->getHeaderLine('Access-Control-Allow-Methods'))->toBe('PUT')
            ->and(strtolower($ok->getHeaderLine('Access-Control-Allow-Headers')))->toBe('content-type');
    }

    expect($preflight('http://evil.example', 'PUT')->getStatusCode())->toBe(403)
        ->and($preflight('http://localhost:8088', 'DELETE')->getHeaderLine('Access-Control-Allow-Methods'))->toBe('')
        ->and($preflight('http://localhost:8088', 'GET')->getHeaderLine('Access-Control-Allow-Methods'))->toBe('')
        ->and($preflight('http://localhost:8088', 'PUT', 'x-amz-acl')->getHeaderLine('Access-Control-Allow-Headers'))->not->toContain('x-amz-acl');
});

test('the signer refuses what makes no sense to sign', function (): void {
    $store = StorageProbe::store();

    expect(fn () => $store->presignPut('a/b', 'image/jpeg', 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $store->presignPut('a/b', "image/jpeg\r\nX-Evil: 1", 10))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $store->presignPut('a/b', 'image/jpeg; charset=x', 10))->toThrow(InvalidArgumentException::class);
});
