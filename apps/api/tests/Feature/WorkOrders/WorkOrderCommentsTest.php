<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\WorkOrders\Models\WorkOrderComment;
use App\Modules\WorkOrders\Support\WorkOrderStatuses;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Flow;
use Tests\Support\OpenApiContract;
use Tests\Support\Orders;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenant;
use Tests\Support\Tenants;

// US-WO-25 (comments, append-only), US-WO-24 (closed and cancelled are read only), US-SEC-06 (the Technician: only his orders), US-SEC-12 (the text
// is plain and escaped by the screen), BR-WO-40, BR-WO-41, BR-WO-31, data-model.md 7.21: `GET` and `POST /work-orders/{id}/comments`.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    config(['serviceflow.rate_limits.api_authenticated_per_user_per_minute' => 1000000]);
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $this->fx = Orders::fixtures($this->a);
    $this->tech = Orders::technician($this->a);
    $this->owner = SignedIn::as($this, $this->a, 'owner');
    $this->order = Flow::order($this->a, $this->fx, 'in_progress', $this->tech);
});

/** The comments of the company, read inside its context (row level security hides them from a connection that has none). */
function commentCount(Tenant $tenant): int
{
    return $tenant->run(fn (): int => WorkOrderComment::query()->count());
}

test('AC-WO-25-01: a comment has the author and the instant, is listed oldest first, and the order counts it', function (): void {
    $response = $this->owner->post("/api/v1/work-orders/$this->order/comments", ['body' => 'Portaria avisada.']);

    $response->assertCreated();
    OpenApiContract::assertOperation($response, 'createWorkOrderComment', 201);
    expect($response->json('data'))->toMatchArray(['body' => 'Portaria avisada.', 'visibility' => 'internal'])
        ->and($response->json('data.author'))->toBe(['id' => (string) $this->a->owner->getKey(), 'name' => $this->a->owner->name, 'role_key' => 'owner'])
        ->and($response->headers->get('Location'))->toBe("/api/v1/work-orders/$this->order/comments");

    $this->owner->post("/api/v1/work-orders/$this->order/comments", ['body' => 'Segundo comentário.'])->assertCreated();
    $list = $this->owner->get("/api/v1/work-orders/$this->order/comments");
    $list->assertOk();
    OpenApiContract::assertOperation($list, 'listWorkOrderComments', 200);
    expect(array_column($list->json('data'), 'body'))->toBe(['Portaria avisada.', 'Segundo comentário.'])
        ->and($list->json('meta'))->toBe(['limit' => 25, 'has_more' => false, 'next_cursor' => null, 'prev_cursor' => null])
        ->and($this->owner->get("/api/v1/work-orders/$this->order")->json('data.counts.comments'))->toBe(2);
});

test('the roles that comment: the office anywhere, the Technician only on the orders that are his; a comment of the Technician is internal and has his role', function (): void {
    foreach (['owner', 'administrator', 'dispatcher'] as $role) {
        $response = SignedIn::as($this, $this->a, $role)->post("/api/v1/work-orders/$this->order/comments", ['body' => "Comentário de $role."]);
        $response->assertCreated();
        expect($response->json('data.author.role_key'))->toBe($role);
    }

    $technician = SignedIn::as($this, $this->a, 'technician');
    $own = $technician->post("/api/v1/work-orders/$this->order/comments", ['body' => 'Cheguei ao local.']);
    $own->assertCreated();
    expect($own->json('data.author.role_key'))->toBe('technician')->and($own->json('data.visibility'))->toBe('internal');
    // he reads all the comments of his order, the office's included
    expect($technician->get("/api/v1/work-orders/$this->order/comments")->json('data'))->toHaveCount(4);

    // the order of another technician, and one that is nobody's, are not his: 404, the same answer as for an order that does not exist
    $other = Flow::order($this->a, $this->fx, 'in_progress', Orders::otherTechnician($this->a));
    $unassigned = Flow::order($this->a, $this->fx, 'open');
    foreach ([$other, $unassigned, (string) Str::uuid()] as $id) {
        $technician->post("/api/v1/work-orders/$id/comments", ['body' => 'Não deveria.'])->assertNotFound();
        $technician->get("/api/v1/work-orders/$id/comments")->assertNotFound();
    }
    expect(commentCount($this->a))->toBe(4);
});

test('AC-WO-24-01: a comment is accepted in every status but closed and cancelled, which answer 409 work_order_locked with the status and no row', function (string $status): void {
    $id = Flow::order($this->a, $this->fx, $status, in_array($status, ['open', 'cancelled'], true) ? null : $this->tech);
    $before = commentCount($this->a);

    $response = $this->owner->post("/api/v1/work-orders/$id/comments", ['body' => 'Comentário no status '.$status.'.']);

    if (in_array($status, WorkOrderStatuses::LOCKED, true)) {
        $response->assertStatus(409);
        OpenApiContract::assertOperation($response, 'createWorkOrderComment', 409);
        expect($response->json('code'))->toBe('work_order_locked')->and($response->json('current_status'))->toBe($status)->and($response->json('action'))->toBe('comment')
            ->and(commentCount($this->a))->toBe($before);
        // a closed or cancelled order is still READ: the comments it has are there
        $this->owner->get("/api/v1/work-orders/$id/comments")->assertOk();
    } else {
        $response->assertCreated();
        expect(commentCount($this->a))->toBe($before + 1);
    }
})->with(WorkOrderStatuses::ALL);

test('the database refuses the comment of a locked order too, whatever the application does (a trigger)', function (): void {
    $closed = Flow::order($this->a, $this->fx, 'closed', $this->tech);

    expect(fn () => $this->a->run(fn () => WorkOrderComment::query()->create(['work_order_id' => $closed, 'author_user_id' => (string) $this->a->owner->getKey(), 'body' => 'x'])))
        ->toThrow(QueryException::class, 'read only');
});

test('append-only: the application role has neither UPDATE nor DELETE on the comments, and a trigger refuses both to anyone else (BR-WO-41)', function (): void {
    $this->owner->post("/api/v1/work-orders/$this->order/comments", ['body' => 'Para sempre.'])->assertCreated();

    expect(DB::selectOne("select has_table_privilege('sf_app', 'work_order_comments', 'UPDATE') as u, has_table_privilege('sf_app', 'work_order_comments', 'DELETE') as d"))->toMatchObject(['u' => false, 'd' => false])
        ->and(DB::selectOne("select count(*) as n from pg_trigger where tgrelid = 'work_order_comments'::regclass and tgname = 'work_order_comments_append_only'")->n)->toBe(1)
        ->and(fn () => DB::transaction(fn () => DB::table('work_order_comments')->update(['body' => 'Outro texto.'])))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('work_order_comments')->delete()))->toThrow(QueryException::class)
        ->and($this->a->run(fn () => WorkOrderComment::query()->value('body')))->toBe('Para sempre.');
});

test('AC-SEC-12 and US-WO-25: the text is plain: a script and markup are stored and returned as the characters they are, within 5000 characters', function (): void {
    $text = "<script>alert('x')</script> <img src=x onerror=alert(1)> {{7*7}} $\u{7B}jndi} \u{202E}texto\n  com quebra";

    $response = $this->owner->post("/api/v1/work-orders/$this->order/comments", ['body' => $text]);

    $response->assertCreated();
    expect($response->json('data.body'))->toBe($text)
        ->and($response->headers->get('Content-Type'))->toContain('application/json')
        ->and($this->a->run(fn () => WorkOrderComment::query()->value('body')))->toBe($text);

    $max = str_repeat('é', 5000);
    $this->owner->post("/api/v1/work-orders/$this->order/comments", ['body' => $max])->assertCreated();
    $this->owner->post("/api/v1/work-orders/$this->order/comments", ['body' => $max.'x'])->assertStatus(422)->assertJsonPath('errors.body.0.code', 'too_long');
});

test('AC-WO-25-02: an empty or blank text, a NUL, bytes that are not UTF-8, a number, a field that is not in the contract and a company_id are 422 and nothing is written', function (): void {
    $uri = "/api/v1/work-orders/$this->order/comments";

    foreach ([
        'empty' => [['body' => ''], 'body'],
        'blanks' => [['body' => "   \n\t "], 'body'],
        'missing' => [[], 'body'],
        'number' => [['body' => 12345], 'body'],
        'list' => [['body' => ['a']], 'body'],
        'bad visibility' => [['body' => 'ok', 'visibility' => 'public'], 'visibility'],
        'forged company' => [['body' => 'ok', 'company_id' => (string) $this->b->company->getKey()], 'company_id'],
        'forged author' => [['body' => 'ok', 'author_user_id' => (string) $this->b->owner->getKey()], 'author_user_id'],
        'created_at' => [['body' => 'ok', 'created_at' => '2000-01-01T00:00:00Z'], 'created_at'],
    ] as $case => [$body, $field]) {
        $response = $this->owner->post($uri, $body);
        $response->assertStatus(422);
        OpenApiContract::assertOperation($response, 'createWorkOrderComment', 422);
        expect($response->json("errors.$field"))->not->toBeNull($case);
    }

    $nul = $this->owner->raw('POST', $uri, '{"body":"a\u0000b"}', 'application/json');
    $utf = $this->owner->raw('POST', $uri, "{\"body\":\"a\xffb\"}", 'application/json');
    expect($nul->getStatusCode())->toBe(422)->and($nul->json('errors.body.0.code'))->toBe('invalid_format')
        ->and($utf->getStatusCode())->toBe(422)->and($utf->json('errors.body'))->not->toBeNull()
        ->and(commentCount($this->a))->toBe(0);
});

test('BR-WO-40: visibility customer needs work_orders.comment_public: the Technician has 403 field_forbidden, the office may', function (): void {
    $technician = SignedIn::as($this, $this->a, 'technician');
    $denied = $technician->post("/api/v1/work-orders/$this->order/comments", ['body' => 'Para o cliente.', 'visibility' => 'customer']);

    $denied->assertForbidden();
    OpenApiContract::assertOperation($denied, 'createWorkOrderComment', 403);
    expect($denied->json('code'))->toBe('field_forbidden')->and(commentCount($this->a))->toBe(0);

    $this->owner->post("/api/v1/work-orders/$this->order/comments", ['body' => 'Para o cliente.', 'visibility' => 'customer'])->assertCreated()->assertJsonPath('data.visibility', 'customer');
    $technician->post("/api/v1/work-orders/$this->order/comments", ['body' => 'Interno.', 'visibility' => 'internal'])->assertCreated();
});

test('there is no way to edit or remove a comment: the routes do not exist', function (): void {
    $id = $this->owner->post("/api/v1/work-orders/$this->order/comments", ['body' => 'Fixo.'])->json('data.id');

    foreach (['patch', 'put', 'delete'] as $method) {
        expect($this->owner->{$method}("/api/v1/work-orders/$this->order/comments/$id", ['body' => 'Outro.'])->getStatusCode())->toBeIn([404, 405]);
    }
    expect($this->a->run(fn () => WorkOrderComment::query()->whereKey($id)->value('body')))->toBe('Fixo.');
});

test('US-SEC-01 and BR-TEN-04: another company, an id that is not a UUID and an order that does not exist are the same 404 for read and write', function (): void {
    $foreign = Flow::order($this->b, Orders::fixtures($this->b), 'in_progress', Orders::technician($this->b));
    $same = $this->owner->get('/api/v1/work-orders/'.(string) Str::uuid().'/comments');

    foreach ([$foreign, 'not-a-uuid', (string) Str::uuid()] as $id) {
        $read = $this->owner->get("/api/v1/work-orders/$id/comments");
        $write = $this->owner->post("/api/v1/work-orders/$id/comments", ['body' => 'Entre empresas.']);
        $read->assertNotFound();
        $write->assertNotFound();
        OpenApiContract::assertOperation($read, 'listWorkOrderComments', 404);
        OpenApiContract::assertOperation($write, 'createWorkOrderComment', 404);
        expect($read->json('code'))->toBe($same->json('code'))->and($read->json('detail'))->toBe($same->json('detail'));
    }
    expect(commentCount($this->a))->toBe(0);
});

test('AC-WO-33: the event comment_added is written with the id of the comment and never its text, and the timeline shows it', function (): void {
    $text = 'Texto secreto do comentário.';
    $commentId = $this->owner->post("/api/v1/work-orders/$this->order/comments", ['body' => $text])->json('data.id');

    $event = $this->a->run(fn () => AuditLog::query()->where('event_type', 'work_order.comment_added')->firstOrFail());
    expect($event->entity_id)->toBe($this->order)->and($event->changes)->toEqual(['comment_id' => ['old' => null, 'new' => $commentId]])
        ->and(json_encode($event->getAttributes()))->not->toContain('Texto secreto')
        ->and($event->actor_user_id)->toBe((string) $this->a->owner->getKey());

    $timeline = $this->owner->get("/api/v1/work-orders/$this->order/history");
    expect($timeline->json('data.0.event_type'))->toBe('comment_added')->and($timeline->content())->not->toContain('Texto secreto');
});

test('pages by cursor: oldest first, every comment once, the cursor of another order or a forged one is 422, more than 100 is 422', function (): void {
    foreach (range(1, 7) as $n) {
        $this->owner->post("/api/v1/work-orders/$this->order/comments", ['body' => "Comentário $n"])->assertCreated();
    }

    $seen = [];
    $cursor = null;
    $pages = 0;
    do {
        $response = $this->owner->get("/api/v1/work-orders/$this->order/comments?limit=3".($cursor === null ? '' : '&cursor='.urlencode($cursor)));
        $response->assertOk();
        OpenApiContract::assertOperation($response, 'listWorkOrderComments', 200);
        array_push($seen, ...array_column($response->json('data'), 'body'));
        $cursor = $response->json('meta.next_cursor');
        $pages++;
    } while ($cursor !== null && $pages < 10);

    expect($seen)->toBe(array_map(fn (int $n): string => "Comentário $n", range(1, 7)))->and($pages)->toBe(3);

    // the cursor belongs to the order that issued it
    $otherOrder = Flow::order($this->a, $this->fx, 'in_progress', $this->tech);
    $first = $this->owner->get("/api/v1/work-orders/$this->order/comments?limit=3")->json('meta.next_cursor');
    $foreign = $this->owner->get("/api/v1/work-orders/$otherOrder/comments?cursor=".urlencode($first));
    $foreign->assertStatus(422);
    OpenApiContract::assertOperation($foreign, 'listWorkOrderComments', 422);
    $this->owner->get("/api/v1/work-orders/$this->order/comments?cursor=forged.value")->assertStatus(422);
    $this->owner->get("/api/v1/work-orders/$this->order/comments?limit=101")->assertStatus(422);
    $this->owner->get("/api/v1/work-orders/$this->order/comments?limit=0")->assertStatus(422);
});

test('US-SEC-06: the Technician loses the comments with the order when it is reassigned', function (): void {
    $technician = SignedIn::as($this, $this->a, 'technician');
    $this->owner->post("/api/v1/work-orders/$this->order/comments", ['body' => 'Visível ao técnico.'])->assertCreated();
    $technician->get("/api/v1/work-orders/$this->order/comments")->assertOk();

    $other = Orders::otherTechnician($this->a);
    Flow::do($this->a, $this->order, 'pause');
    Flow::reassign($this->a, $this->order, $other);

    $technician->get("/api/v1/work-orders/$this->order/comments")->assertNotFound();
    $technician->post("/api/v1/work-orders/$this->order/comments", ['body' => 'Perdi a ordem.'])->assertNotFound();
});

test('AC-WO-25-02: the Technician comments on his own closed order: 409 work_order_locked (the order is his, so it is not a 404), and he still reads the comments', function (): void {
    $this->owner->post("/api/v1/work-orders/$this->order/comments", ['body' => 'Antes de fechar.'])->assertCreated();
    collect(['complete', 'close'])->each(fn (string $action) => Flow::do($this->a, $this->order, $action));
    $technician = SignedIn::as($this, $this->a, 'technician');

    $response = $technician->post("/api/v1/work-orders/$this->order/comments", ['body' => 'Tarde demais.']);

    $response->assertStatus(409);
    OpenApiContract::assertOperation($response, 'createWorkOrderComment', 409);
    expect($response->json('code'))->toBe('work_order_locked')->and(commentCount($this->a))->toBe(1)
        ->and($technician->get("/api/v1/work-orders/$this->order/comments")->json('data.0.body'))->toBe('Antes de fechar.');
});
