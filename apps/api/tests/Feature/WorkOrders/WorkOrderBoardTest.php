<?php

use App\Support\Http\Listing\Cursor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\OpenApiContract;
use Tests\Support\Orders;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-WO-03 criterion 6 (the read-only board of SCR-09): the columns with their totals and first cards, "load more" by CURSOR for each column (the first
// use of the cursor on a real route), the filters, `include_closed`, the 403 of the Technician, and the cursor that is forged, of another company
// or of another column.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    config(['serviceflow.rate_limits.api_authenticated_per_user_per_minute' => 1000000]);
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $this->fx = Orders::fixtures($this->a);
    $this->fx2 = Orders::fixtures($this->a, ' Dois');
    $this->disp = SignedIn::as($this, $this->a, 'dispatcher');
    $this->tech = Orders::technician($this->a);
});

/** Seven open orders (three of them urgent, one high) and one in each of the other statuses. */
function boardOrders(object $test): array
{
    $open = [];
    foreach (['low', 'normal', 'urgent', 'normal', 'high', 'urgent', 'urgent'] as $priority) {
        $open[] = Orders::inStatus($test->a, $test->fx, 'open', null, ['priority' => $priority]);
    }
    foreach (['assigned', 'scheduled', 'in_progress', 'waiting', 'completed', 'closed'] as $status) {
        Orders::inStatus($test->a, $test->fx2, $status, $test->tech, ['priority' => 'normal']);
    }
    Orders::inStatus($test->a, $test->fx2, 'cancelled');

    return $open;
}

function column(TestResponse $board, string $status): array
{
    return collect($board->json('data.columns'))->firstWhere('status', $status);
}

test('US-WO-03: the board has six columns in the order of the workflow, each with its total and the cards, the urgent first and the newest first among equals', function (): void {
    $open = boardOrders($this);

    $board = $this->disp->get('/api/v1/work-orders/board');

    $board->assertOk();
    OpenApiContract::assertOperation($board, 'getWorkOrderBoard');
    expect(array_column($board->json('data.columns'), 'status'))->toBe(['open', 'assigned', 'scheduled', 'in_progress', 'waiting', 'completed'])
        ->and(array_column($board->json('data.columns'), 'total'))->toBe([7, 1, 1, 1, 1, 1])
        ->and(column($board, 'open')['next_cursor'])->toBeNull();

    $cards = column($board, 'open')['items'];
    // urgent: the three of them, the last created first; then high; then the normal ones; then low
    expect(array_column($cards, 'priority'))->toBe(['urgent', 'urgent', 'urgent', 'high', 'normal', 'normal', 'low'])
        ->and(array_column(array_slice($cards, 0, 3), 'id'))->toBe([$open[6], $open[5], $open[2]])
        ->and($cards[0]['customer']['name'])->toBe('Condomínio Aurora')->and($cards[0])->not->toHaveKey('description');
});

test('include_closed adds the columns closed and cancelled at the end', function (): void {
    boardOrders($this);

    $board = $this->disp->get('/api/v1/work-orders/board?include_closed=true');

    OpenApiContract::assertOperation($board, 'getWorkOrderBoard');
    expect(array_column($board->json('data.columns'), 'status'))->toBe(['open', 'assigned', 'scheduled', 'in_progress', 'waiting', 'completed', 'closed', 'cancelled'])
        ->and(array_column(array_slice($board->json('data.columns'), 6), 'total'))->toBe([1, 1]);
});

test('"load more": a column pages by cursor with no card repeated or skipped, the total of the column stays, and the last page has no cursor', function (): void {
    $open = boardOrders($this);

    $first = $this->disp->get('/api/v1/work-orders/board?limit=3');
    $cursor = column($first, 'open')['next_cursor'];
    expect(column($first, 'open')['items'])->toHaveCount(3)->and($cursor)->toBeString()->and(column($first, 'open')['total'])->toBe(7)
        ->and(column($first, 'assigned')['next_cursor'])->toBeNull();

    $seen = array_column(column($first, 'open')['items'], 'id');
    $pages = 0;
    while ($cursor !== null) {
        $page = $this->disp->get('/api/v1/work-orders/board/open?limit=3&cursor='.urlencode($cursor));
        $page->assertOk();
        OpenApiContract::assertOperation($page, 'getWorkOrderBoardColumn');
        expect($page->json('meta.total'))->toBe(7)->and($page->json('meta.limit'))->toBe(3);
        $seen = [...$seen, ...array_column($page->json('data'), 'id')];
        $cursor = $page->json('meta.next_cursor');
        expect($page->json('meta.has_more'))->toBe($cursor !== null);
        $pages++;
    }

    expect($pages)->toBe(2)->and($seen)->toHaveCount(7)->and(array_unique($seen))->toHaveCount(7)->and($seen)->toEqualCanonicalizing($open);
});

test('a card created while the user loads more is not a repeat and does not shift the pages (keyset, not offset)', function (): void {
    boardOrders($this);
    $first = $this->disp->get('/api/v1/work-orders/board?limit=3');
    $cursor = column($first, 'open')['next_cursor'];
    $seen = array_column(column($first, 'open')['items'], 'id');

    // a new urgent order lands at the top of the column while the user is on the first page
    $new = Orders::inStatus($this->a, $this->fx, 'open', null, ['priority' => 'urgent']);
    $next = $this->disp->get('/api/v1/work-orders/board/open?limit=3&cursor='.urlencode($cursor));

    expect(array_column($next->json('data'), 'id'))->not->toContain($new)->and(array_intersect($seen, array_column($next->json('data'), 'id')))->toBe([]);
});

test('the filters of the list are the filters of the board: search, priority, technician, customer and service narrow the columns and the totals', function (): void {
    boardOrders($this);

    $urgent = $this->disp->get('/api/v1/work-orders/board?priority=urgent');
    $byCustomer = $this->disp->get('/api/v1/work-orders/board?customer_id='.$this->fx2['customer']);
    $byTechnician = $this->disp->get('/api/v1/work-orders/board?technician_id='.$this->tech);

    expect(array_column($urgent->json('data.columns'), 'total'))->toBe([3, 0, 0, 0, 0, 0])
        ->and(array_column($byCustomer->json('data.columns'), 'total'))->toBe([0, 1, 1, 1, 1, 1])
        ->and(array_column($byTechnician->json('data.columns'), 'total'))->toBe([0, 1, 1, 1, 1, 1])
        ->and(array_column($this->disp->get('/api/v1/work-orders/board?search=aurora')->json('data.columns'), 'total'))->toBe([7, 1, 1, 1, 1, 1])
        ->and(array_column($this->disp->get('/api/v1/work-orders/board?search=dois')->json('data.columns'), 'total'))->toBe([0, 1, 1, 1, 1, 1])
        ->and(array_column($this->disp->get('/api/v1/work-orders/board?service_id='.$this->fx2['service'])->json('data.columns'), 'total'))->toBe([0, 1, 1, 1, 1, 1]);
    $filtered = $this->disp->get('/api/v1/work-orders/board/open?priority=urgent&limit=2');
    expect($filtered->json('meta.total'))->toBe(3)->and($filtered->json('data'))->toHaveCount(2)->and($filtered->json('meta.has_more'))->toBeTrue();
});

test('AC-SEC-01-02: the board never counts or shows an order of another company', function (): void {
    boardOrders($this);
    $fxB = Orders::fixtures($this->b);
    Orders::create($this->b, $fxB);
    Orders::create($this->b, $fxB);

    $board = $this->disp->get('/api/v1/work-orders/board');

    expect(column($board, 'open')['total'])->toBe(7)->and(array_column(column($board, 'open')['items'], 'id'))->toHaveCount(7)
        ->and(array_sum(array_column($this->disp->get('/api/v1/work-orders/board?technician_id='.Str::uuid())->json('data.columns'), 'total')))->toBe(0);
});

test('BR-PER-05: the Technician is a 403 on the board and on its columns, with or without a cursor; the office roles read it', function (): void {
    $technician = SignedIn::as($this, $this->a, 'technician');
    boardOrders($this);

    foreach (['/api/v1/work-orders/board', '/api/v1/work-orders/board/open', '/api/v1/work-orders/board/open?limit=2'] as $path) {
        $response = $technician->get($path);
        $response->assertForbidden();
        OpenApiContract::assertOperation($response, str_starts_with($path, '/api/v1/work-orders/board/') ? 'getWorkOrderBoardColumn' : 'getWorkOrderBoard', 403);
    }
    foreach (['owner', 'administrator'] as $role) {
        SignedIn::as($this, $this->a, $role)->get('/api/v1/work-orders/board')->assertOk();
    }
});

test('the cursor is bound to the list that made it: a forged, a truncated, an old and a foreign one are a 422 on `cursor`', function (): void {
    boardOrders($this);
    $good = column($this->disp->get('/api/v1/work-orders/board?limit=3'), 'open')['next_cursor'];
    [$payload, $signature] = explode('.', $good);

    $forged = rtrim(strtr(base64_encode(json_encode(['v' => [4, 1, '00000000-0000-0000-0000-000000000000'], 's' => json_decode(base64_decode(strtr($payload, '-_', '+/')), true)['s']])), '+/', '-_'), '=');
    foreach ([$forged.'.'.$signature, $payload, $payload.'.', substr($good, 0, -3), 'not-a-cursor', str_repeat('a', 513)] as $bad) {
        $response = $this->disp->get('/api/v1/work-orders/board/open?cursor='.urlencode($bad));
        $response->assertStatus(422);
        expect($response->json('errors.cursor'))->not->toBeNull();
        OpenApiContract::assertOperation($response, 'getWorkOrderBoardColumn', 422);
    }
    $this->disp->get('/api/v1/work-orders/board/open?cursor='.urlencode($good))->assertOk();
});

test('a cursor of another column is a 422, and so is one of the same column minted by another company: it leads nowhere', function (): void {
    boardOrders($this);
    $open = column($this->disp->get('/api/v1/work-orders/board?limit=3'), 'open')['next_cursor'];

    // the cursor of the column "open" does not open the column "assigned", although both are sorted the same way
    $this->disp->get('/api/v1/work-orders/board/assigned?cursor='.urlencode($open))->assertStatus(422)->assertJsonPath('errors.cursor.0.code', 'invalid_format');
    // it does open the column it came from
    $this->disp->get('/api/v1/work-orders/board/open?cursor='.urlencode($open))->assertOk();

    // the cursor that a user of company B holds for ITS column "open" is a 422 for company A, and the other way round
    $fxB = Orders::fixtures($this->b);
    foreach (range(1, 4) as $i) {
        Orders::create($this->b, $fxB);
    }
    $dispB = SignedIn::as($this, $this->b, 'dispatcher');
    $cursorB = column($dispB->get('/api/v1/work-orders/board?limit=2'), 'open')['next_cursor'];
    expect($cursorB)->toBeString();
    $this->disp->get('/api/v1/work-orders/board/open?cursor='.urlencode($cursorB))->assertStatus(422)->assertJsonPath('errors.cursor.0.code', 'invalid_format');
    $dispB->get('/api/v1/work-orders/board/open?cursor='.urlencode($open))->assertStatus(422);
    $dispB->get('/api/v1/work-orders/board/open?cursor='.urlencode($cursorB))->assertOk();
});

test('even a cursor signed for the list reaches only rows of the company of the request (RLS and the tenant scope are the barrier, not the signature)', function (): void {
    boardOrders($this);
    $fxB = Orders::fixtures($this->b);
    $inB = Orders::create($this->b, $fxB, ['priority' => 'low']);
    // a cursor that sorts before everything: the first page of the company A from the start of the sort
    $cursor = Cursor::encode([99, 999999999, 'ffffffff-ffff-ffff-ffff-ffffffffffff'], substr(sha1(json_encode([[['work_orders.priority_weight', 'desc'], ['work_orders.number_seq', 'desc'], ['work_orders.id', 'desc']], $this->a->id().'|board|open'], JSON_THROW_ON_ERROR)), 0, 12));

    $page = $this->disp->get('/api/v1/work-orders/board/open?limit=100&cursor='.urlencode($cursor));

    $page->assertOk();
    expect($page->json('data'))->toHaveCount(7)->and(array_column($page->json('data'), 'id'))->not->toContain($inB);
});

test('a value outside the contract is a 422 on its field, never a 500', function (string $path, string $field): void {
    $response = $this->disp->get($path);

    $response->assertStatus(422);
    expect($response->json("errors.$field"))->not->toBeNull();
})->with([
    ['/api/v1/work-orders/board?limit=0', 'limit'], ['/api/v1/work-orders/board?limit=101', 'limit'], ['/api/v1/work-orders/board?limit=abc', 'limit'], ['/api/v1/work-orders/board?include_closed=maybe', 'include_closed'],
    ['/api/v1/work-orders/board?priority=critical', 'priority'], ['/api/v1/work-orders/board?technician_id=x', 'technician_id'], ['/api/v1/work-orders/board?search=%00', 'search'],
    ['/api/v1/work-orders/board/waiting_for_godot', 'status'], ['/api/v1/work-orders/board/open?limit=1000', 'limit'], ['/api/v1/work-orders/board/open?priority=critical', 'priority'],
    ['/api/v1/work-orders/board/open?cursor=%ff%fe', 'cursor'],
]);

test('NFR-PERF-05: the number of queries of the board does not grow with the cards', function (): void {
    $count = function (): int {
        $n = 0;
        DB::listen(function () use (&$n): void {
            $n++;
        });
        $this->disp->get('/api/v1/work-orders/board?include_closed=true')->assertOk();

        return $n;
    };
    Orders::inStatus($this->a, $this->fx, 'open');
    $small = $count();
    foreach (range(1, 12) as $i) {
        Orders::inStatus($this->a, $this->fx2, $i % 2 ? 'open' : 'assigned', $i % 2 ? null : $this->tech);
    }

    expect($count())->toBe($small);
});
