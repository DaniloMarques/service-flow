<?php

namespace App\Modules\Customers\Documents;

use App\Modules\Tenancy\TenantContext;
use RuntimeException;

/**
 * The blind hash of a document (ADR-0015, BR-CUS-04): HMAC-SHA-256 of "company id: normalized document" under
 * DOCUMENT_HASH_KEY, a key that is not the APP_KEY. The same document in two companies gives two hashes (ISO-28), so the hash
 * proves nothing outside the tenant; the company is the one of the context, never an argument.
 */
final class DocumentHasher
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function hash(DocumentNumber $document): string
    {
        return hash_hmac('sha256', $this->tenant->id().':'.$document->value, $this->key());
    }

    public function version(): int
    {
        return (int) config('serviceflow.documents.hash_key_version');
    }

    private function key(): string
    {
        $key = config('serviceflow.documents.hash_key');
        if (! is_string($key) || $key === '') {
            // The message names the setting, never a value
            throw new RuntimeException('DOCUMENT_HASH_KEY is not configured.');
        }

        return str_starts_with($key, 'base64:') ? (string) base64_decode(substr($key, 7), true) : $key;
    }
}
