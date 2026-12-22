<?php

namespace App\Modules\Files\Storage;

use Aws\Exception\AwsException;
use Aws\S3\S3Client;

/**
 * The only door to the object storage (ADR-0006). It speaks plain S3 through the client of the Laravel "s3" disk, so
 * SeaweedFS, Garage, R2 or AWS differ by configuration only (NFR-PORT-04). The bucket is private: there is no URL of
 * an object that the browser can call, except the presigned PUT of an upload.
 */
final class ObjectStore
{
    public function __construct(
        private readonly S3Client $client,
        private readonly PutSigner $signer,
        private readonly string $bucket,
        private readonly int $putTtlSeconds,
        private readonly int $deliveryTtlSeconds,
    ) {}

    public function presignPut(string $key, string $contentType, int $contentLength): SignedUpload
    {
        return $this->signer->sign($key, $contentType, $contentLength, $this->putTtlSeconds);
    }

    /**
     * Path and query of a short lived presigned GET for the INTERNAL host, to be handed to Nginx through
     * X-Accel-Redirect under `$internalPrefix`. Nginx repeats the Host the URL was signed for.
     */
    public function internalGetPath(string $key, string $internalPrefix): string
    {
        $command = $this->client->getCommand('GetObject', ['Bucket' => $this->bucket, 'Key' => $key]);
        $uri = $this->client->createPresignedRequest($command, '+'.$this->deliveryTtlSeconds.' seconds')->getUri();

        return rtrim($internalPrefix, '/').$uri->getPath().'?'.$uri->getQuery();
    }

    /** Null when the object does not exist. */
    public function head(string $key): ?ObjectHead
    {
        try {
            $result = $this->client->headObject(['Bucket' => $this->bucket, 'Key' => $key]);
        } catch (AwsException $e) {
            if ($this->isMissing($e)) {
                return null;
            }
            throw $e;
        }

        return new ObjectHead((int) $result['ContentLength'], (string) ($result['ContentType'] ?? ''), trim((string) ($result['ETag'] ?? ''), '"'));
    }

    /**
     * The first bytes of the object together with its ETag, total size and content type, all from the SAME response (a ranged GET):
     * a `HEAD` and a `GET` are two requests, and the object can be written again between them. Null when it does not exist.
     */
    public function probe(string $key, int $length): ?ObjectProbe
    {
        try {
            $result = $this->client->getObject([
                'Bucket' => $this->bucket,
                'Key' => $key,
                'Range' => 'bytes=0-'.max(0, $length - 1),
            ]);
        } catch (AwsException $e) {
            if ($this->isMissing($e)) {
                return null;
            }
            // An object of zero bytes has no range to give: it is there, and it is empty
            if ($e->getAwsErrorCode() === 'InvalidRange') {
                return new ObjectProbe('', '', 0, '');
            }
            throw $e;
        }

        $bytes = (string) $result['Body'];
        // `Content-Range: bytes 0-15/2048` says the total; without it the whole object came back
        $size = preg_match('#/(\d+)$#', (string) ($result['ContentRange'] ?? ''), $m) === 1 ? (int) $m[1] : strlen($bytes);

        return new ObjectProbe($bytes, trim((string) ($result['ETag'] ?? ''), '"'), $size, (string) ($result['ContentType'] ?? ''));
    }

    /** The first bytes of the object (Range request), empty when it does not exist. */
    public function firstBytes(string $key, int $length): string
    {
        try {
            $result = $this->client->getObject([
                'Bucket' => $this->bucket,
                'Key' => $key,
                'Range' => 'bytes=0-'.max(0, $length - 1),
            ]);
        } catch (AwsException $e) {
            if ($this->isMissing($e)) {
                return '';
            }
            throw $e;
        }

        return (string) $result['Body'];
    }

    /** Deleting a missing object is not an error (S3 semantics): the call is idempotent. */
    public function delete(string $key): void
    {
        $this->client->deleteObject(['Bucket' => $this->bucket, 'Key' => $key]);
    }

    /**
     * The objects under a prefix with the instant they were last written, in the order of the engine (the cleanup of the orphans, BR-WO-42). Keys
     * come from the bucket itself, so the caller still has to ask `StorageKey` whether they are under its company before it deletes any.
     *
     * @return \Generator<int, array{key: string, modified: \DateTimeImmutable}>
     */
    public function objectsUnder(string $prefix): \Generator
    {
        foreach ($this->client->getPaginator('ListObjectsV2', ['Bucket' => $this->bucket, 'Prefix' => $prefix]) as $page) {
            foreach ($page['Contents'] ?? [] as $object) {
                yield ['key' => (string) $object['Key'], 'modified' => \DateTimeImmutable::createFromInterface($object['LastModified'])];
            }
        }
    }

    /**
     * The names one level below a prefix ("directories"), for example the company ids under the root of the keys (StorageKey::ROOT).
     *
     * @return list<string>
     */
    public function foldersUnder(string $prefix): array
    {
        $folders = [];
        foreach ($this->client->getPaginator('ListObjectsV2', ['Bucket' => $this->bucket, 'Prefix' => $prefix, 'Delimiter' => '/']) as $page) {
            foreach ($page['CommonPrefixes'] ?? [] as $common) {
                $folders[] = trim(substr((string) $common['Prefix'], strlen($prefix)), '/');
            }
        }

        return $folders;
    }

    public function bucket(): string
    {
        return $this->bucket;
    }

    private function isMissing(AwsException $e): bool
    {
        return $e->getStatusCode() === 404 || in_array($e->getAwsErrorCode(), ['NoSuchKey', 'NotFound'], true);
    }
}
