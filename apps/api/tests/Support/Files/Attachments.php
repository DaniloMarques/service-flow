<?php

namespace Tests\Support\Files;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Tenant;

/** Rows of the proof table (`tests_attachments`) and their objects in the bucket of the tests. */
final class Attachments
{
    /**
     * Creates the row (inside the tenant, so row level security applies) and the object when `$body` is given.
     *
     * @param  array<string, mixed>  $row  overrides of the columns
     * @return array{id: string, key: string}
     */
    public static function make(Tenant $tenant, ?string $body, string $objectType = 'application/pdf', array $row = []): array
    {
        $key = 'companies/'.$tenant->id().'/work-orders/'.Str::uuid7().'/attachments/'.Str::uuid7();
        $id = (string) Str::uuid7();

        if ($body !== null) {
            StorageProbe::putObject($key, $body, $objectType);
        }

        $tenant->run(fn () => DB::table('tests_attachments')->insert([
            'id' => $id,
            'company_id' => $tenant->id(),
            'storage_key' => $key,
            'content_type' => 'application/pdf',
            'declared_size_bytes' => $body === null ? 0 : strlen($body),
            'status' => 'pending',
            'original_filename' => 'laudo.pdf',
            ...$row,
        ]));

        return ['id' => $id, 'key' => $key];
    }

    /** @return object{status: string, rejection_reason: ?string, verified_size_bytes: ?int}|null */
    public static function row(Tenant $tenant, string $id): ?object
    {
        return $tenant->run(fn () => DB::table('tests_attachments')->where('id', $id)->first());
    }

    public static function pdf(int $size = 200): string
    {
        return '%PDF-1.7 '.str_repeat('a', $size - 9);
    }

    public static function jpeg(int $size = 200): string
    {
        return "\xFF\xD8\xFF\xE0".str_repeat('j', $size - 4);
    }
}
