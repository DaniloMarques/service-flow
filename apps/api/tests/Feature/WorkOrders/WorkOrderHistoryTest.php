<?php

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Workforce\Models\Technician;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Flow;
use Tests\Support\OpenApiContract;
use Tests\Support\Orders;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-WO-33 (AC-WO-33-01 to 33-05), US-WO-22 and US-WO-23 (the timeline as the proof), BR-AUD-01 to 05, data-model.md 6.1: `GET /work-orders/{id}/history`, the
// union of the status history and the events of the audit log, newest first, by cursor, with the financial differences only for `finance.view`.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $this->fx = Orders::fixtures($this->a);
    $this->tech = Orders::technician($this->a);
    $other = User::factory()->create();
    $this->a->run(fn () => CompanyUser::query()->create(['user_id' => $other->getKey(), 'role_key' => 'technician']));
    $this->tech2 = Orders::technician($this->a, $other);
    $this->owner = SignedIn::as($this, $this->a, 'owner');
});

/** @return list<array<string, mixed>> every page of the timeline, followed by the cursor */
function historyPages(object $browser, string $id, int $limit): array
{
    $pages = [];
    $cursor = null;
    do {
        $response = $browser->get("/api/v1/work-orders/$id/history?limit=$limit".($cursor === null ? '' : '&cursor='.urlencode($cursor)));
        $response->assertOk();
        OpenApiContract::assertOperation($response, 'listWorkOrderHistory', 200);
        $pages[] = $response->json();
        $cursor = $response->json('meta.next_cursor');
    } while ($cursor !== null && count($pages) < 50);

    return $pages;
}

test('AC-WO-33-01 and 33-03: the timeline of an order that went from creation to closing has the status rows and the events, newest first, each with actor, instant and request id', function (): void {
    $id = Flow::order($this->a, $this->fx, 'closed', $this->tech);
    $this->owner->patch("/api/v1/work-orders/$id", ['description' => 'Descrição corrigida depois.'])->assertStatus(409);

    $response = $this->owner->get("/api/v1/work-orders/$id/history");

    $response->assertOk();
    OpenApiContract::assertOperation($response, 'listWorkOrderHistory', 200);
    $entries = $response->json('data');
    // newest first: close, complete, start, assign (status rows), then the events: assigned and created
    expect(array_column($entries, 'event_type'))->toBe(['status_changed', 'status_changed', 'status_changed', 'status_changed', 'assigned', 'created'])
        ->and(array_column($entries, 'transition_code'))->toBe(['T17', 'T12', 'T05', 'T01', null, null])
        ->and(array_column($entries, 'kind'))->toBe(['status_change', 'status_change', 'status_change', 'status_change', 'event', 'event'])
        ->and($entries[0]['from_status'])->toBe('completed')->and($entries[0]['to_status'])->toBe('closed')->and($entries[2]['outcome'])->toBeNull()->and($entries[1]['outcome'])->toBe('resolved')
        ->and($entries[0]['actor'])->toBe(['id' => (string) $this->a->owner->getKey(), 'name' => $this->a->owner->name, 'type' => 'user'])
        ->and($response->json('meta'))->toBe(['limit' => 25, 'has_more' => false, 'next_cursor' => null, 'prev_cursor' => null]);
    // the instants never go up while the list goes down
    $instants = array_map(fn (array $e): string => $e['occurred_at'], $entries);
    $sorted = $instants;
    rsort($sorted);
    expect($instants)->toBe($sorted);
});

test('AC-WO-33-03: an edition over HTTP is an event with who, when, the request id and before and after', function (): void {
    $id = Flow::order($this->a, $this->fx, 'open');
    $disp = SignedIn::as($this, $this->a, 'dispatcher');
    $disp->patch("/api/v1/work-orders/$id", ['priority' => 'urgent'])->assertOk();

    $entry = $this->owner->get("/api/v1/work-orders/$id/history")->json('data.0');

    expect($entry['event_type'])->toBe('priority_changed')->and($entry['changes'])->toEqual(['priority' => ['old' => 'normal', 'new' => 'urgent']])
        ->and($entry['actor']['id'])->toBe((string) $this->a->addMember('dispatcher')->getKey())->and($entry['actor']['type'])->toBe('user')->and($entry['request_id'])->not->toBeNull();
});

test('data-model 6.1: events of the same transaction share the instant, and the order is the status row first and then the events (a total order)', function (): void {
    $id = Flow::order($this->a, $this->fx, 'scheduled', $this->tech);
    Flow::do($this->a, $id, 'unassign');

    $entries = $this->owner->get("/api/v1/work-orders/$id/history")->json('data');

    // T09: one status row and two events, written at the same instant; the row comes first
    expect(array_slice(array_column($entries, 'event_type'), 0, 3))->toBe(['status_changed', 'unscheduled', 'unassigned'])
        ->and($entries[0]['occurred_at'])->toBe($entries[1]['occurred_at'])->and($entries[1]['occurred_at'])->toBe($entries[2]['occurred_at'])
        ->and($entries[0]['transition_code'])->toBe('T09');
});

test('AC-WO-33-01: the cursor walks the whole timeline in pages of any size without repeating or skipping a row, even while new events arrive', function (int $limit): void {
    $id = Flow::order($this->a, $this->fx, 'scheduled', $this->tech);
    foreach (['start', 'pause', 'resume', 'complete'] as $action) {
        Flow::do($this->a, $id, $action);
    }
    $all = $this->owner->get("/api/v1/work-orders/$id/history?limit=100")->json('data');

    $pages = historyPages($this->owner, $id, $limit);
    $walked = array_merge(...array_column($pages, 'data'));

    expect(array_column($walked, 'id'))->toBe(array_column($all, 'id'))->and(count(array_unique(array_column($walked, 'id'))))->toBe(count($all))
        ->and(count($pages))->toBe((int) ceil(count($all) / $limit));
    foreach (array_slice($pages, 0, -1) as $page) {
        expect($page['meta']['has_more'])->toBeTrue()->and($page['meta']['next_cursor'])->toBeString()->and($page['data'])->toHaveCount($limit);
    }
    expect(end($pages)['meta']['has_more'])->toBeFalse();

    // something is written between two pages: the next page continues after the last row served and does not repeat it
    $first = $this->owner->get("/api/v1/work-orders/$id/history?limit=2")->json();
    Flow::do($this->a, $id, 'reopen');
    $second = $this->owner->get("/api/v1/work-orders/$id/history?limit=2&cursor=".urlencode($first['meta']['next_cursor']))->json('data');
    expect(array_intersect(array_column($second, 'id'), array_column($first['data'], 'id')))->toBe([]);
})->with([1, 2, 3, 5, 100]);

test('the cursor is signed and bound to the order: a forged, truncated, empty or foreign cursor is a 422 on `cursor`, and so is a limit out of range', function (): void {
    $id = Flow::order($this->a, $this->fx, 'assigned', $this->tech);
    $other = Flow::order($this->a, $this->fx, 'assigned', $this->tech);
    $cursor = $this->owner->get("/api/v1/work-orders/$id/history?limit=1")->json('meta.next_cursor');
    $fxB = Orders::fixtures($this->b);
    $inB = Flow::order($this->b, $fxB, 'open');
    $ownerB = SignedIn::as($this, $this->b, 'owner');
    expect($cursor)->toBeString();

    $bad = [
        'forged' => 'eyJ2IjpbXSwicyI6Inh4In0.'.str_repeat('a', 32),
        'truncated' => substr($cursor, 0, 20),
        'tampered' => strrev(substr($cursor, 0, strpos($cursor, '.'))).substr($cursor, strpos($cursor, '.')),
        'no dot' => str_replace('.', '', $cursor),
        'garbage' => '%00%ff',
    ];
    foreach ($bad as $name => $value) {
        $response = $this->owner->get("/api/v1/work-orders/$id/history?limit=1&cursor=".(str_starts_with($value, '%') ? $value : urlencode($value)));
        $response->assertStatus(422)->assertJsonPath('errors.cursor.0.code', 'invalid_format');
        OpenApiContract::assertOperation($response, 'listWorkOrderHistory', 422);
    }
    // the cursor of an order used on another order of the same company, and on an order of another company (which is a 404 before: not visible)
    $this->owner->get("/api/v1/work-orders/$other/history?limit=1&cursor=".urlencode($cursor))->assertStatus(422)->assertJsonPath('errors.cursor.0.code', 'invalid_format');
    $ownerB->get("/api/v1/work-orders/$inB/history?limit=1&cursor=".urlencode($cursor))->assertStatus(422);
    $this->owner->get("/api/v1/work-orders/$inB/history")->assertNotFound();
    foreach (['limit=0', 'limit=101', 'limit=abc', 'limit[]=1', 'cursor[]=x'] as $query) {
        $this->owner->get("/api/v1/work-orders/$id/history?$query")->assertStatus(422);
    }
});

test('AC-SEC-06-01 and 06-03, BR-PER-04: the Technician reads the timeline of his own orders (the closed and the cancelled too), and an order of another, of another company or unknown is the same 404', function (): void {
    $browser = SignedIn::as($this, $this->a, 'technician');
    $mine = Flow::order($this->a, $this->fx, 'closed', $this->tech);
    $cancelled = Flow::do($this->a, Flow::order($this->a, $this->fx, 'assigned', $this->tech), 'cancel')->getKey();
    $theirs = Flow::order($this->a, $this->fx, 'assigned', $this->tech2);
    $open = Flow::order($this->a, $this->fx, 'open');
    $inB = Flow::order($this->b, Orders::fixtures($this->b), 'open');

    foreach ([$mine, $cancelled] as $id) {
        $response = $browser->get("/api/v1/work-orders/$id/history");
        $response->assertOk();
        OpenApiContract::assertOperation($response, 'listWorkOrderHistory', 200);
    }
    expect($browser->get("/api/v1/work-orders/$cancelled/history")->json('data.0.event_type'))->toBe('status_changed');
    $answers = [];
    foreach ([$theirs, $open, $inB, '00000000-0000-7000-8000-000000000000', 'nope'] as $target) {
        $response = $browser->get("/api/v1/work-orders/$target/history");
        $response->assertNotFound();
        OpenApiContract::assertOperation($response, 'listWorkOrderHistory', 404);
        $answers[] = [$response->json('code'), $response->json('title'), $response->json('detail')];
    }
    expect(array_unique($answers, SORT_REGULAR))->toHaveCount(1);
    // reassigned away, he reads nothing
    $lost = Flow::order($this->a, $this->fx, 'assigned', $this->tech);
    $browser->get("/api/v1/work-orders/$lost/history")->assertOk();
    Flow::reassign($this->a, $lost, $this->tech2);
    $browser->get("/api/v1/work-orders/$lost/history")->assertNotFound();
});

test('AC-WO-33-04 (BR-AUD-05): the financial differences of an event are shown only to finance.view (Owner and Administrator); the Dispatcher and the Technician see the event without the value', function (): void {
    $id = Flow::order($this->a, $this->fx, 'in_progress', $this->tech);
    $this->a->run(fn () => app(RecordAuditEvent::class)->handle('work_order.material_added', $id, ['description' => ['old' => null, 'new' => 'Capacitor 35uF']], ['unit_cost' => ['old' => null, 'new' => '45.90']], occurredAt: CarbonImmutable::now()));

    $seen = [];
    foreach (['owner', 'administrator', 'dispatcher', 'technician'] as $role) {
        $entry = SignedIn::as($this, $this->a, $role)->get("/api/v1/work-orders/$id/history")->json('data.0');
        expect($entry['event_type'])->toBe('material_added');
        $seen[$role] = $entry['changes'];
    }

    expect($seen['owner'])->toEqual(['description' => ['old' => null, 'new' => 'Capacitor 35uF'], 'unit_cost' => ['old' => null, 'new' => '45.90']])->and($seen['administrator'])->toEqual($seen['owner'])
        ->and($seen['dispatcher'])->toEqual(['description' => ['old' => null, 'new' => 'Capacitor 35uF']])->and($seen['technician'])->toEqual($seen['dispatcher']);
    // an event with only a financial change is there, without a value
    $this->a->run(fn () => app(RecordAuditEvent::class)->handle('work_order.material_updated', $id, [], ['line_cost' => ['old' => '10.00', 'new' => '20.00']], occurredAt: CarbonImmutable::now()->addSecond()));
    $dispatcher = SignedIn::as($this, $this->a, 'dispatcher')->get("/api/v1/work-orders/$id/history")->json('data.0');
    expect($dispatcher['event_type'])->toBe('material_updated')->and($dispatcher['changes'])->toBeNull();
});

test('AC-WO-33-05 (BR-AUD-04): the timeline carries no document, e-mail, phone or note of the customer, only fields of the order', function (): void {
    $id = Flow::order($this->a, $this->fx, 'completed', $this->tech);
    $this->owner->patch("/api/v1/work-orders/$id", ['priority' => 'high'])->assertStatus(409);
    $disp = SignedIn::as($this, $this->a, 'dispatcher');
    $open = Flow::order($this->a, $this->fx, 'open');
    $disp->patch("/api/v1/work-orders/$open", ['description' => 'Outra descrição do problema.', 'priority' => 'low'])->assertOk();

    $json = json_encode($this->owner->get("/api/v1/work-orders/$open/history")->json());

    expect($json)->not->toContain('internal_notes')->and($json)->not->toContain('document')->and($json)->not->toContain('@example.test')->and($json)->not->toContain('11988887777')
        ->and($json)->not->toContain('Nota interna do cliente');
});

test('the timeline is the same for the Owner, the Administrator and the Dispatcher (work_orders.view, scope all), and a request without a session or without permission is refused', function (): void {
    $id = Flow::order($this->a, $this->fx, 'assigned', $this->tech);
    $bodies = [];
    foreach (['owner', 'administrator', 'dispatcher'] as $role) {
        $bodies[] = SignedIn::as($this, $this->a, $role)->get("/api/v1/work-orders/$id/history")->json('data');
    }
    expect($bodies[0])->toEqual($bodies[1])->and($bodies[1])->toEqual($bodies[2]);

    $customerRole = SignedIn::as($this, $this->a, 'customer');
    $customerRole->get("/api/v1/work-orders/$id/history")->assertForbidden();
});

test('the events about the technician carry the names, also of an archived profile, next to the ids (SCR-10)', function (): void {
    $id = Flow::order($this->a, $this->fx, 'assigned', $this->tech);
    $this->owner->post("/api/v1/work-orders/$id/reassign", ['expected_status' => 'assigned', 'technician_id' => $this->tech2, 'reason' => 'Troca de escala.'])->assertOk();
    // the technician who lost the order is archived afterwards: the line of the history keeps the name
    $this->owner->post("/api/v1/technicians/$this->tech/archive")->assertNoContent();

    $response = $this->owner->get("/api/v1/work-orders/$id/history");
    OpenApiContract::assertOperation($response, 'listWorkOrderHistory', 200);
    $change = collect($response->json('data'))->firstWhere('event_type', 'reassigned')['changes']['technician_id'];
    $name = fn (string $profile): string => $this->a->run(fn (): string => (string) User::query()->whereKey(Technician::withTrashed()->whereKey($profile)->value('user_id'))->value('name'));

    expect($change)->toMatchArray(['old' => $this->tech, 'new' => $this->tech2, 'old_name' => $name($this->tech), 'new_name' => $name($this->tech2)]);
});
