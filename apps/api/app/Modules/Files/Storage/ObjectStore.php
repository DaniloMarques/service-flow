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

        return new ObjectHead((int) $result['ContentLength'], (string) ($result['ContentType'] ?? ''));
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

    public function bucket(): string
    {
        return $this->bucket;
    }

    private function isMissing(AwsException $e): bool
    {
        return $e->getStatusCode() === 404 || in_array($e->getAwsErrorCode(), ['NoSuchKey', 'NotFound'], true);
    }
}
