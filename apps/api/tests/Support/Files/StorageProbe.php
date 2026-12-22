<?php

namespace Tests\Support\Files;

use App\Modules\Files\Storage\ObjectStore;
use Aws\S3\S3Client;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Psr\Http\Message\ResponseInterface;

/**
 * Helpers of the storage tests, all against the REAL engine of the Compose stack (bucket of the tests).
 * The presigned URL is signed for the public host (localhost:8334) and sent to the container address with that Host
 * header, which is what the browser's request looks like once the port mapping has done its job.
 */
final class StorageProbe
{
    public const PUBLIC_HOST = 'localhost:8334';

    /** @var list<string> */
    private static array $keys = [];

    public static function store(): ObjectStore
    {
        return app(ObjectStore::class);
    }

    public static function client(): S3Client
    {
        $adapter = Storage::disk('s3');
        assert($adapter instanceof AwsS3V3Adapter);

        return $adapter->getClient();
    }

    public static function bucket(): string
    {
        return (string) config('filesystems.disks.s3.bucket');
    }

    /** A key that the cleanup knows, under the prefix of the tests. */
    public static function key(): string
    {
        return self::$keys[] = 'tests/'.Str::uuid()->toString();
    }

    /** Makes the cleanup delete an object that the code under test created. */
    public static function track(string $key): string
    {
        return self::$keys[] = $key;
    }

    /** Uploads an object with the admin credentials (no presigned URL): a hostile or ordinary client of the bucket. */
    public static function putObject(string $key, string $body, string $contentType): void
    {
        self::$keys[] = $key;
        self::client()->putObject(['Bucket' => self::bucket(), 'Key' => $key, 'Body' => $body, 'ContentType' => $contentType]);
    }

    /**
     * PUT to a presigned URL. `$sendType` null means no Content-Type header at all. `$body` may be a string or a
     * callable returning chunks (no length: chunked transfer). Returns the HTTP status and the error code of the XML.
     *
     * @return array{status: int, code: string}
     */
    public static function put(string $url, string|callable $body, ?string $sendType, string $hostHeader = self::PUBLIC_HOST): array
    {
        $internal = parse_url((string) config('filesystems.disks.s3.endpoint'));
        $target = preg_replace('#^https?://[^/]+#', ($internal['scheme'] ?? 'http').'://'.($internal['host'] ?? 'storage').':'.($internal['port'] ?? 8333), $url);

        $headers = ['Host' => $hostHeader];
        if ($sendType !== null) {
            $headers['Content-Type'] = $sendType;
        }

        $response = (new Client(['http_errors' => false, 'timeout' => 60]))->request('PUT', (string) $target, [
            'headers' => $headers,
            'body' => is_callable($body) ? Utils::streamFor($body) : $body,
        ]);

        preg_match('#<Code>([^<]+)</Code>#', (string) $response->getBody(), $match);

        return ['status' => $response->getStatusCode(), 'code' => $match[1] ?? ''];
    }

    /** Anonymous or raw request to the internal address. @param array<string, string> $headers */
    public static function raw(string $method, string $path, array $headers = []): ResponseInterface
    {
        return (new Client(['http_errors' => false, 'timeout' => 30]))->request($method, rtrim((string) config('filesystems.disks.s3.endpoint'), '/').$path, ['headers' => $headers]);
    }

    public static function cleanup(): void
    {
        foreach (array_unique(self::$keys) as $key) {
            self::client()->deleteObject(['Bucket' => self::bucket(), 'Key' => $key]);
        }
        self::$keys = [];
    }
}
