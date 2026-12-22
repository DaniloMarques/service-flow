<?php

namespace App\Modules\Files\Storage;

use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * The only place that builds an object key (multi-tenancy.md 7, ADR-0006 item 7, BR-TEN-08, ARQ-10).
 *
 * A key is `companies/{company_id}/...` from the TenantContext and ids of the database, never from a file name, a path or
 * any text the client sent, so `../`, slashes and another company's prefix cannot get in. The prefix is not a permission
 * boundary (the application holds one set of credentials): the boundary is that code asks `assertOwned()` before it
 * signs, reads or deletes an object, and loads the attachment row through the tenant scope.
 */
final class StorageKey
{
    /** The first segment of every key; the cleanup lists the companies that have objects by it. */
    public const ROOT = 'companies/';

    public function __construct(private readonly TenantContext $tenant) {}

    public function attachment(string $workOrderId, string $attachmentId): string
    {
        return $this->prefix().'work-orders/'.$this->uuid($workOrderId).'/attachments/'.$this->uuid($attachmentId);
    }

    /** Where every attachment of the company lives: the cleanup walks it to find the objects that no row owns (BR-WO-42). */
    public function attachmentsPrefix(): string
    {
        return $this->prefix().'work-orders/';
    }

    public function branding(string $objectId): string
    {
        return $this->prefix().'branding/'.$this->uuid($objectId);
    }

    /** Whether the key lies under the prefix of the company of the context. */
    public function owns(string $key): bool
    {
        return str_starts_with($key, $this->prefix()) && ! str_contains($key, '..') && ! str_contains($key, '//');
    }

    /** @throws LogicException when the key is not under the prefix of the company of the context */
    public function assertOwned(string $key): void
    {
        if (! $this->owns($key)) {
            throw new LogicException('Object key outside the prefix of the company.');
        }
    }

    private function prefix(): string
    {
        return self::ROOT.$this->tenant->id().'/';
    }

    private function uuid(string $id): string
    {
        return Str::isUuid($id) ? strtolower($id) : throw new InvalidArgumentException('An object key is built from UUIDs only.');
    }
}
