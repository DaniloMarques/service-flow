<?php

namespace App\Modules\Files\Branding;

use App\Modules\Files\Attachments\FileSignature;
use App\Modules\Files\Storage\ObjectSeal;
use App\Modules\Files\Storage\ObjectStore;
use App\Modules\Files\Storage\StorageKey;
use App\Modules\Tenancy\TenantContext;
use App\Support\Http\ProblemException;
use Illuminate\Support\Str;

/**
 * The upload of the company logo (US-TEN-04, BR-SEC-03, BR-TEN-08): the same pipeline as an attachment, with a signed upload id
 * in place of a row. `issue()` presigns the PUT of a key built by StorageKey (companies/{company_id}/branding/{uuid}) and signs
 * what it promised (company, object, declared type and size). `verify()` runs after the browser sent the file: it checks the
 * signature of the id, then the OBJECT itself (real size, content type, magic bytes) as the attachment verifier does, and deletes
 * an object that fails. JPEG, PNG and WebP only; SVG is refused (it can carry script), and so is anything above 10 MB.
 */
final class LogoUploads
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    public const TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /** How long the upload id may be confirmed (the presigned PUT itself lives 10 minutes). */
    private const ID_TTL_SECONDS = 3600;

    public function __construct(
        private readonly ObjectStore $store,
        private readonly StorageKey $keys,
        private readonly TenantContext $tenant,
        private readonly ObjectSeal $seal,
    ) {}

    /** @return array{upload_id: string, method: string, url: string, headers: array<string, string>, expires_at: \DateTimeImmutable, max_size_bytes: int} */
    public function issue(string $contentType, int $sizeBytes): array
    {
        $objectId = (string) Str::uuid7();
        $upload = $this->store->presignPut($this->keys->branding($objectId), $contentType, $sizeBytes);

        return [
            'upload_id' => $this->encode(['c' => $this->tenant->id(), 'o' => $objectId, 't' => $contentType, 's' => $sizeBytes, 'e' => time() + self::ID_TTL_SECONDS]),
            'method' => 'PUT',
            'url' => $upload->url,
            'headers' => [...$upload->headers(), 'Content-Length' => (string) $sizeBytes],
            'expires_at' => $upload->expiresAt,
            'max_size_bytes' => self::MAX_BYTES,
        ];
    }

    /** @throws ProblemException 422 on the field `upload_id` when the id is forged, expired, foreign or the object does not match */
    public function verify(string $uploadId): VerifiedLogo
    {
        $claim = $this->decode($uploadId);
        $key = $this->keys->branding($claim['o']);
        $this->keys->assertOwned($key);

        // One read: the ETag that is kept is the one of the bytes that were checked
        $object = $this->seal->inspect($key, FileSignature::PROBE_LENGTH);
        if ($object === null) {
            throw $this->invalid();
        }

        $declared = FileSignature::normalize($claim['t']);
        $matches = $object->size === $claim['s']
            && $object->size <= self::MAX_BYTES
            && $object->etag !== ''
            && FileSignature::normalize($object->contentType) === $declared
            && FileSignature::detect($object->bytes) === $declared;

        if (! $matches) {
            $this->store->delete($key);

            throw $this->invalid();
        }

        return new VerifiedLogo($key, $declared, $object->size, $object->etag);
    }

    public function discard(string $key): void
    {
        $this->keys->assertOwned($key);
        $this->store->delete($key);
    }

    private function invalid(): ProblemException
    {
        return new ProblemException('validation_failed', ['errors' => ['upload_id' => [['code' => 'upload_invalid', 'message' => 'O envio expirou ou o arquivo não confere com o tipo declarado.']]]]);
    }

    /** @param  array<string, mixed>  $claim */
    private function encode(array $claim): string
    {
        $payload = rtrim(strtr(base64_encode((string) json_encode($claim)), '+/', '-_'), '=');

        return $payload.'.'.$this->sign($payload);
    }

    /** @return array{c: string, o: string, t: string, s: int, e: int} */
    private function decode(string $uploadId): array
    {
        [$payload, $signature] = array_pad(explode('.', $uploadId, 2), 2, '');
        $claim = hash_equals($this->sign($payload), $signature) ? json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true) : null;

        $valid = is_array($claim)
            && is_string($claim['c'] ?? null) && $claim['c'] === $this->tenant->id()
            && is_string($claim['o'] ?? null) && Str::isUuid($claim['o'])
            && is_string($claim['t'] ?? null) && in_array($claim['t'], self::TYPES, true)
            && is_int($claim['s'] ?? null) && is_int($claim['e'] ?? null) && $claim['e'] > time();

        if (! $valid) {
            throw $this->invalid();
        }

        /** @var array{c: string, o: string, t: string, s: int, e: int} $claim */
        return $claim;
    }

    private function sign(string $payload): string
    {
        return substr(hash_hmac('sha256', 'logo-upload|'.$payload, (string) config('app.key')), 0, 32);
    }
}
