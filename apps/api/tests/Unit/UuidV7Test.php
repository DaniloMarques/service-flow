<?php

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

function modelUuid(): string
{
    $model = new class extends Model
    {
        use HasUuids;
    };

    return $model->newUniqueId();
}

test('HasUuids generates version 7 UUIDs', function (): void {
    $id = modelUuid();

    expect(Str::isUuid($id, 7))->toBeTrue()
        ->and(Uuid::fromString($id)->getFields()->getVersion())->toBe(7);
});

test('the UUID v7 timestamp is the generation time', function (): void {
    $before = (int) (microtime(true) * 1000);
    $id = modelUuid();
    $after = (int) (microtime(true) * 1000);

    $timestamp = (int) Uuid::fromString($id)->getDateTime()->format('Uv');

    expect($timestamp)->toBeGreaterThanOrEqual($before)->toBeLessThanOrEqual($after);
});

test('UUIDs generated in sequence sort in generation order', function (): void {
    $ids = [];
    for ($i = 0; $i < 2000; $i++) {
        $ids[] = modelUuid();
    }

    $sorted = $ids;
    sort($sorted, SORT_STRING);

    expect($sorted)->toBe($ids)->and(array_unique($ids))->toHaveCount(2000);
});

test('PostgreSQL 18 has uuidv7 returning a native uuid of version 7', function (): void {
    $row = DB::selectOne('select uuid_extract_version(uuidv7()) as version, pg_typeof(uuidv7())::text as type, (uuidv7(interval \'-1 hour\') < uuidv7()) as shifted');

    expect($row->version)->toBe(7)->and($row->type)->toBe('uuid')->and($row->shifted)->toBeTrue();
});

test('uuidv7 in PostgreSQL is increasing inside one session', function (): void {
    $row = DB::selectOne(
        'select bool_and(u > prev) as ordered, count(distinct u) as total
         from (select u, lag(u) over (order by n) as prev from (select n, uuidv7() as u from generate_series(1, 1000) n) t) x
         where prev is not null',
    );

    expect($row->ordered)->toBeTrue()->and($row->total)->toBe(999);
});

test('PostgreSQL orders application UUIDs like the application does', function (): void {
    $ids = [];
    for ($i = 0; $i < 200; $i++) {
        $ids[] = modelUuid();
    }
    shuffle($ids);

    $literal = '{'.implode(',', $ids).'}';
    $fromDatabase = array_map(
        fn ($row) => $row->id,
        DB::select('select id::text as id from unnest(?::uuid[]) as id order by id', [$literal]),
    );

    $expected = $ids;
    sort($expected, SORT_STRING);

    expect($fromDatabase)->toBe($expected);
});
