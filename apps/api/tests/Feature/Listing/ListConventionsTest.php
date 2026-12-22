<?php

use App\Support\Http\Listing\Cursor;
use App\Support\Http\Listing\CursorRequest;
use App\Support\Http\Listing\CursorResponse;
use App\Support\Http\Listing\ListRequest;
use App\Support\Http\Listing\PagedResponse;
use App\Support\Http\Listing\Sorting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Cleanup;
use Tests\Support\OpenApiContract;
use Tests\Support\Tenants;
use Tests\Support\TestTables;

// the reusable list conventions (conventions.md 3.1, 4 and 5) over a throwaway tenant table with FORCE RLS.

final class TestItemsListRequest extends ListRequest
{
    protected function sortableFields(): array
    {
        return ['name', 'score', 'created_at'];
    }

    protected function defaultSort(): string
    {
        return '-created_at';
    }

    protected function filterRules(): array
    {
        return [
            'search' => self::SEARCH,
            'status' => ['sometimes', 'string', 'max:100'],
            'include_archived' => self::FLAG,
        ];
    }
}

final class TestItemsCursorRequest extends CursorRequest {}

beforeEach(function (): void {
    Cleanup::all();
    $owner = DB::connection('pgsql_owner');
    $owner->unprepared('DROP TABLE IF EXISTS tests_list_items');
    $owner->unprepared(<<<'SQL'
        CREATE TABLE tests_list_items (
            id uuid PRIMARY KEY DEFAULT uuidv7(),
            company_id uuid NOT NULL REFERENCES companies (id),
            name varchar(50) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'open',
            archived boolean NOT NULL DEFAULT false,
            score int NOT NULL,
            created_at timestamptz(6) NOT NULL DEFAULT now()
        )
        SQL);
    $owner->unprepared(TestTables::policySql('tests_list_items'));

    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');

    $this->seed = function (object $tenant, int $count): array {
        return $tenant->run(function () use ($tenant, $count): array {
            $ids = [];
            for ($i = 1; $i <= $count; $i++) {
                $id = (string) Str::uuid7();
                $ids[] = $id;
                DB::insert('insert into tests_list_items (id, company_id, name, status, archived, score, created_at) values (?, ?, ?, ?, ?, ?, ?)', [
                    $id, $tenant->id(), sprintf('Item %03d', $i), $i % 3 === 0 ? 'done' : ($i % 2 === 0 ? 'assigned' : 'open'), $i % 10 === 0, $i % 5,
                    sprintf('2026-12-20 10:%02d:00.%06d+00', intdiv($i, 4) % 60, $i),
                ]);
            }

            return $ids;
        });
    };

    Route::get('api/v1/tests/items', function (TestItemsListRequest $request) {
        $query = DB::table('tests_list_items')->select('id', 'name', 'status', 'score');
        if ($request->filled('search')) {
            $query->where('name', 'ilike', '%'.$request->validated('search').'%');
        }
        if ($statuses = $request->csv('status')) {
            $query->whereIn('status', $statuses);
        }
        if (! $request->flag('include_archived')) {
            $query->where('archived', false);
        }
        $page = $request->pageQuery();
        Sorting::apply($query, $page->sorts, ['name' => 'name', 'score' => 'score', 'created_at' => 'created_at']);

        return PagedResponse::make($query, $page, fn ($row): array => (array) $row, $request);
    });

    Route::get('api/v1/tests/feed', function (TestItemsCursorRequest $request) {
        $query = DB::table('tests_list_items')->select('id', 'name', 'score');

        return CursorResponse::make($query, [['score', 'desc'], ['id', 'asc']], $request->cursorQuery(), fn ($row): array => (array) $row);
    });

    Route::get('api/v1/tests/feed-by-time', function (TestItemsCursorRequest $request) {
        $query = DB::table('tests_list_items')->select('id', 'name', 'created_at');

        return CursorResponse::make($query, [['created_at', 'desc'], ['id', 'desc']], $request->cursorQuery(), fn ($row): array => (array) $row);
    });
});

afterEach(function (): void {
    DB::connection('pgsql_owner')->unprepared('DROP TABLE IF EXISTS tests_list_items');
    Cleanup::all();
});

/** GET inside the tenant of the owner, as JSON. */
function listAs(object $tenant, string $uri): TestResponse
{
    return $tenant->run(fn () => test()->getJson($uri));
}

test('the first page has 25 items, the envelope data, meta and links, and the total counts only the own company', function (): void {
    ($this->seed)($this->a, 60);
    ($this->seed)($this->b, 7);

    $response = listAs($this->a, '/api/v1/tests/items?include_archived=true&sort=name')->assertOk();

    expect($response->json('data'))->toHaveCount(25)
        ->and($response->json('meta'))->toBe(['page' => 1, 'per_page' => 25, 'total' => 60, 'last_page' => 3, 'from' => 1, 'to' => 25])
        ->and($response->json('links'))->toBe([
            'first' => '/api/v1/tests/items?include_archived=true&sort=name&per_page=25&page=1',
            'last' => '/api/v1/tests/items?include_archived=true&sort=name&per_page=25&page=3',
            'prev' => null,
            'next' => '/api/v1/tests/items?include_archived=true&sort=name&per_page=25&page=2',
        ])
        ->and(listAs($this->b, '/api/v1/tests/items?include_archived=true')->json('meta.total'))->toBe(7);

    OpenApiContract::assertSchema(json_encode($response->json('meta')), ['$ref' => '#/components/schemas/PageMeta'], 'PageMeta');
    OpenApiContract::assertSchema(json_encode($response->json('links')), ['$ref' => '#/components/schemas/PageLinks'], 'PageLinks');
});

test('the last page, a page past the end and an empty list answer the same shape', function (): void {
    ($this->seed)($this->a, 60);

    $last = listAs($this->a, '/api/v1/tests/items?include_archived=true&per_page=25&page=3')->assertOk();
    expect($last->json('data'))->toHaveCount(10)
        ->and($last->json('meta.from'))->toBe(51)->and($last->json('meta.to'))->toBe(60)
        ->and($last->json('links.next'))->toBeNull()
        ->and($last->json('links.prev'))->toContain('page=2');

    $past = listAs($this->a, '/api/v1/tests/items?include_archived=true&page=9')->assertOk();
    expect($past->json('data'))->toBe([])
        ->and($past->json('meta.from'))->toBeNull()->and($past->json('meta.to'))->toBeNull()
        ->and($past->json('links.prev'))->toContain('page=3');

    $empty = listAs($this->b, '/api/v1/tests/items')->assertOk();
    expect($empty->json('data'))->toBe([])
        ->and($empty->json('meta'))->toBe(['page' => 1, 'per_page' => 25, 'total' => 0, 'last_page' => 1, 'from' => null, 'to' => null])
        ->and($empty->json('links.next'))->toBeNull();
});

test('per_page above 100, page 0 and a bad type are 422 with stable field codes (never a silent cut)', function (): void {
    ($this->seed)($this->a, 3);

    $over = listAs($this->a, '/api/v1/tests/items?per_page=101')->assertStatus(422);
    expect($over->json('code'))->toBe('validation_failed')
        ->and($over->json('errors.per_page.0.code'))->toBe('out_of_range')
        ->and($over->headers->get('Content-Type'))->toStartWith('application/problem+json');

    expect(listAs($this->a, '/api/v1/tests/items?page=0')->json('errors.page.0.code'))->toBe('out_of_range')
        ->and(listAs($this->a, '/api/v1/tests/items?per_page=abc')->json('errors.per_page.0.code'))->toBe('invalid_format');

    listAs($this->a, '/api/v1/tests/items?per_page=100')->assertOk();
});

test('sort accepts only the declared fields, lists several, and the id tie-break keeps pages stable', function (): void {
    $ids = ($this->seed)($this->a, 40);

    foreach (['secret', 'name,name', '-', 'id', 'name;drop'] as $bad) {
        expect(listAs($this->a, '/api/v1/tests/items?sort='.urlencode($bad))->assertStatus(422)->json('errors.sort.0.code'))->toBe('invalid_choice', $bad);
    }

    // score has only 5 distinct values: without the id tie-break the pages would repeat or skip rows.
    $served = [];
    foreach ([1, 2, 3, 4] as $page) {
        $response = listAs($this->a, "/api/v1/tests/items?include_archived=true&sort=-score&per_page=10&page=$page")->assertOk();
        array_push($served, ...array_column($response->json('data'), 'id'));
    }

    expect($served)->toHaveCount(40)->and(array_unique($served))->toHaveCount(40)->and($served)->toEqualCanonicalizing($ids);

    $scores = array_column(listAs($this->a, '/api/v1/tests/items?include_archived=true&sort=-score,name&per_page=100')->json('data'), 'score');
    $sorted = $scores;
    rsort($sorted);
    expect($scores)->toBe($sorted);
});

test('filters are validated, comma lists and flags work, archived stays out by default and unknown parameters are ignored', function (): void {
    ($this->seed)($this->a, 30);

    expect(listAs($this->a, '/api/v1/tests/items?search=a')->assertStatus(422)->json('errors.search.0.code'))->toBe('too_short')
        ->and(listAs($this->a, '/api/v1/tests/items?include_archived=maybe')->assertStatus(422)->json('errors.include_archived.0.code'))->toBe('invalid_choice');

    // 30 rows: multiples of 10 are archived (3), multiples of 3 are done (10, minus 30), even non multiples of 3 are assigned.
    expect(listAs($this->a, '/api/v1/tests/items?per_page=100')->json('meta.total'))->toBe(27)
        ->and(listAs($this->a, '/api/v1/tests/items?per_page=100&include_archived=true')->json('meta.total'))->toBe(30)
        ->and(listAs($this->a, '/api/v1/tests/items?per_page=100&include_archived=true&status=done')->json('meta.total'))->toBe(10)
        ->and(listAs($this->a, '/api/v1/tests/items?per_page=100&include_archived=true&status=done,assigned')->json('meta.total'))->toBe(20)
        ->and(listAs($this->a, '/api/v1/tests/items?search=item 01&include_archived=true')->json('meta.total'))->toBe(10)
        ->and(listAs($this->a, '/api/v1/tests/items?utm_source=newsletter&prefetch=1')->assertOk()->json('meta.total'))->toBe(27);
});

test('a cursor walk serves every item once, in order, with has_more and no total (ties on the first column)', function (): void {
    $ids = ($this->seed)($this->a, 40);
    ($this->seed)($this->b, 10);

    $served = [];
    $cursor = null;
    $pages = 0;
    do {
        $uri = '/api/v1/tests/feed?limit=7'.($cursor === null ? '' : '&cursor='.urlencode($cursor));
        $response = listAs($this->a, $uri)->assertOk();
        $meta = $response->json('meta');
        OpenApiContract::assertSchema(json_encode($meta), ['$ref' => '#/components/schemas/CursorMeta'], 'CursorMeta');

        expect($meta['limit'])->toBe(7)->and($response->json())->not->toHaveKey('links');
        array_push($served, ...$response->json('data'));
        $cursor = $meta['next_cursor'];
        $pages++;

        expect($meta['has_more'])->toBe($cursor !== null);
    } while ($cursor !== null);

    expect($pages)->toBe(6)->and($served)->toHaveCount(40)
        ->and(array_unique(array_column($served, 'id')))->toHaveCount(40)
        ->and(array_column($served, 'id'))->toEqualCanonicalizing($ids);

    // Order: score descending, then id ascending (mixed directions).
    $expected = $served;
    usort($expected, fn (array $x, array $y): int => [$y['score'], $x['id']] <=> [$x['score'], $y['id']]);
    expect($served)->toBe($expected);
});

test('a cursor on a timestamp keeps its microseconds and is stable when rows are added meanwhile', function (): void {
    ($this->seed)($this->a, 20);

    $first = listAs($this->a, '/api/v1/tests/feed-by-time?limit=8')->assertOk();
    $firstIds = array_column($first->json('data'), 'id');

    // A new item appears at the top of the list while the user reads page 1: page 2 neither repeats nor skips.
    $this->a->run(fn () => DB::insert("insert into tests_list_items (company_id, name, score, created_at) values (?, 'Newest', 1, '2026-12-21 00:00:00+00')", [$this->a->id()]));

    $second = listAs($this->a, '/api/v1/tests/feed-by-time?limit=8&cursor='.urlencode($first->json('meta.next_cursor')))->assertOk();
    $third = listAs($this->a, '/api/v1/tests/feed-by-time?limit=8&cursor='.urlencode($second->json('meta.next_cursor')))->assertOk();

    $all = [...$firstIds, ...array_column($second->json('data'), 'id'), ...array_column($third->json('data'), 'id')];

    expect($all)->toHaveCount(20)->and(array_unique($all))->toHaveCount(20)
        ->and($third->json('meta.has_more'))->toBeFalse()->and($third->json('meta.next_cursor'))->toBeNull();
});

test('a forged, truncated, foreign or oversized cursor and a limit above 100 are 422', function (): void {
    ($this->seed)($this->a, 20);

    $valid = listAs($this->a, '/api/v1/tests/feed?limit=5')->json('meta.next_cursor');
    [$payload, $signature] = explode('.', $valid);
    $forgedPayload = rtrim(strtr(base64_encode(json_encode(['v' => [4, '00000000-0000-7000-8000-000000000000'], 's' => json_decode(base64_decode(strtr($payload, '-_', '+/')), true)['s']])), '+/', '-_'), '=');

    foreach ([$forgedPayload.'.'.$signature, $payload, $payload.'.', substr($valid, 0, -3), 'not-a-cursor', Cursor::encode([1, 'x'], 'other-list')] as $bad) {
        expect(listAs($this->a, '/api/v1/tests/feed?limit=5&cursor='.urlencode($bad))->assertStatus(422)->json('errors.cursor.0.code'))->toBe('invalid_format', $bad);
    }

    // A cursor of another list (another order) is refused too, even with a valid signature.
    expect(listAs($this->a, '/api/v1/tests/feed-by-time?limit=5&cursor='.urlencode($valid))->assertStatus(422)->json('errors.cursor.0.code'))->toBe('invalid_format')
        ->and(listAs($this->a, '/api/v1/tests/feed?limit=101')->assertStatus(422)->json('errors.limit.0.code'))->toBe('out_of_range')
        ->and(listAs($this->a, '/api/v1/tests/feed?cursor='.str_repeat('x', 513))->assertStatus(422)->json('errors.cursor.0.code'))->toBe('too_long');
});

test('company B sees none of the rows of company A in either kind of list, even with the cursor of A', function (): void {
    ($this->seed)($this->a, 20);
    ($this->seed)($this->b, 3);

    $cursorOfA = listAs($this->a, '/api/v1/tests/feed?limit=5')->json('meta.next_cursor');
    $asB = listAs($this->b, '/api/v1/tests/feed?limit=50&cursor='.urlencode($cursorOfA))->assertOk();

    $own = $this->b->run(fn () => DB::table('tests_list_items')->pluck('id')->all());
    expect(array_column($asB->json('data'), 'id'))->each->toBeIn($own);
});
