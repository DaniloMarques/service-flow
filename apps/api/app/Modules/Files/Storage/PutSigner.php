<?php

namespace App\Modules\Files\Storage;

use Aws\Credentials\Credentials;
use DateTimeImmutable;
use GuzzleHttp\Psr7\Request;
use InvalidArgumentException;

/**
 * Presigned PUT URL (SigV4, query string) that signs host, content-type and content-length.
 * The URL is signed for the PUBLIC endpoint, the host the browser calls (STORAGE_PUBLIC_ENDPOINT), which is not the
 * host the API and the worker use inside the Compose network.
 */
final class PutSigner
{
    public function __construct(
        private readonly string $accessKey,
        private readonly string $secretKey,
        private readonly string $region,
        private readonly string $bucket,
        private readonly string $publicEndpoint,
    ) {}

    public function sign(string $key, string $contentType, int $contentLength, int $ttlSeconds): SignedUpload
    {
        if ($contentLength < 1) {
            throw new InvalidArgumentException('The content length to sign must be positive.');
        }
        if ($ttlSeconds < 1 || $ttlSeconds > 3600) {
            throw new InvalidArgumentException('The lifetime of the URL must be between 1 and 3600 seconds.');
        }
        if (preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#', $contentType) !== 1) {
            throw new InvalidArgumentException('The content type must be a bare media type.');
        }

        $path = implode('/', array_map('rawurlencode', explode('/', $key)));
        $request = new Request(
            'PUT',
            rtrim($this->publicEndpoint, '/').'/'.rawurlencode($this->bucket).'/'.$path,
            ['Content-Type' => $contentType, 'Content-Length' => (string) $contentLength],
        );

        $signed = (new PutSignatureV4('s3', $this->region))->presign(
            $request,
            new Credentials($this->accessKey, $this->secretKey),
            time() + $ttlSeconds,
        );

        return new SignedUpload(
            (string) $signed->getUri(),
            $contentType,
            $contentLength,
            new DateTimeImmutable('+'.$ttlSeconds.' seconds'),
        );
    }
}
