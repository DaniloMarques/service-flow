<?php

namespace App\Modules\Files\Storage;

use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\Log;

/**
 * The ETag of an object, kept when it was verified and compared when it is delivered. A presigned PUT stays valid for its
 * 10 minutes after the confirmation, so the same URL could write other bytes over the object that was checked: the ETag changes
 * with the bytes, and an object whose ETag is not the verified one is not delivered. The logo uses it today; the attachments of the
 * orders keep the ETag of `VerifyAttachment` and ask the same question before the delivery. A mismatch is logged (company and
 * reason, never the key, which carries the ids of the company) and the caller answers 404.
 */
final class ObjectSeal
{
    public function __construct(private readonly ObjectStore $store, private readonly TenantContext $tenant) {}

    /**
     * The object as it is NOW, in one read: first bytes, ETag, size and type of the same version. A verification that reads
     * the ETag with a `HEAD` and the bytes with a `GET` can pair the ETag of one write with the bytes of another, and seal the wrong
     * one; this cannot. What the caller checks (size, type, signature) is what the ETag it keeps stands for. Null when the object is gone.
     */
    public function inspect(string $key, int $length): ?ObjectProbe
    {
        return $this->store->probe($key, $length);
    }

    /** True only when the object exists and its ETag is the one that was verified; a missing verified ETag is never intact. */
    public function intact(string $key, ?string $verifiedEtag): bool
    {
        if ($verifiedEtag === null || $verifiedEtag === '') {
            return $this->refuse('no_verified_etag');
        }

        $head = $this->store->head($key);
        if ($head === null) {
            return $this->refuse('object_missing');
        }

        return hash_equals($verifiedEtag, $head->etag) ? true : $this->refuse('etag_changed');
    }

    private function refuse(string $reason): bool
    {
        Log::warning('files.object.not_intact', ['company_id' => $this->tenant->idOrNull(), 'reason' => $reason]);

        return false;
    }
}
