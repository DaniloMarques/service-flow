<?php

namespace App\Modules\Files\Delivery;

use App\Modules\Files\Attachments\AttachmentRecord;
use App\Modules\Files\Attachments\FileSignature;
use App\Modules\Files\Storage\ObjectStore;
use App\Modules\Files\Storage\StorageKey;
use App\Modules\Tenancy\TenantContext;
use App\Support\Http\ProblemException;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Turns an attachment that the caller has ALREADY authorized (tenant scope, order visibility, permission) into the
 * response of the delivery (ADR-0006 E3): 200 with X-Accel-Redirect to the internal Nginx location,
 * which fetches the object from the bucket and sends it with the headers below. The bytes never pass through PHP.
 *
 * What this class still refuses on its own, always as 404 (nothing about the file is revealed): a row that is not
 * `available`, is removed, belongs to another company than the context, has a key outside the prefix of the
 * company (ISO-58), or whose recorded type is not one of the four allowed.
 *
 * The Content-Type is the one recorded in the database. The one stored with the object is ignored (Nginx hides it),
 * because the client chose it at upload and a polyglot file sent as text/html would otherwise run in the app origin
 * (ISO-80). Nginx adds nosniff and Content-Security-Policy: sandbox to everything it serves from the bucket.
 */
final class AttachmentDelivery
{
    public function __construct(
        private readonly ObjectStore $store,
        private readonly TenantContext $tenant,
        private readonly StorageKey $keys,
    ) {}

    public function response(AttachmentRecord $attachment): Response
    {
        $companyId = $this->tenant->id();
        $type = FileSignature::normalize($attachment->contentType);

        if ($attachment->status !== AttachmentRecord::AVAILABLE
            || $attachment->removed
            || $attachment->companyId !== $companyId
            || ! $this->keys->owns($attachment->storageKey)
            || ! in_array($type, FileSignature::ALLOWED_TYPES, true)) {
            throw new ProblemException('not_found');
        }

        $headers = [
            'X-Accel-Redirect' => $this->store->internalGetPath($attachment->storageKey, (string) config('serviceflow.storage.internal_location')),
            'Content-Type' => $type,
            // A file that is not an image is downloaded, never rendered; an image shown by <img> needs no header
            'Cache-Control' => 'private, no-store',
            // Nginx says it again with `always` (and adds the sandbox): the response is safe even where there is no proxy in front of the API
            'X-Content-Type-Options' => 'nosniff',
        ];

        if (! FileSignature::isImage($type)) {
            $headers['Content-Disposition'] = $this->attachmentDisposition($attachment->originalFilename);
        }

        return new Response('', 200, $headers);
    }

    private function attachmentDisposition(?string $filename): string
    {
        $name = trim(preg_replace('/[\x00-\x1f\x7f"\\\\\/]+/u', '_', (string) $filename) ?? '');

        if ($name === '') {
            return HeaderUtils::DISPOSITION_ATTACHMENT;
        }

        $ascii = preg_replace('/[^\x20-\x7e]/u', '_', $name) ?? 'file';

        return HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name, str_replace('%', '_', $ascii));
    }
}
