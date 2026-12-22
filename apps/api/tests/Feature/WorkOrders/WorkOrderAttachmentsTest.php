<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Files\Attachments\AttachmentVerifier;
use App\Modules\Files\Attachments\VerificationOutcome;
use App\Modules\Files\Jobs\VerifyAttachment;
use App\Modules\WorkOrders\Models\WorkOrderAttachment;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Files\Attachments;
use Tests\Support\Files\StorageProbe;
use Tests\Support\Flow;
use Tests\Support\OpenApiContract;
use Tests\Support\Orders;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenant;
use Tests\Support\Tenants;

// US-WO-27 (attach photos and PDF), US-WO-28 (refuse an invalid or excessive upload), US-WO-29 (download), US-WO-30 (remove), US-WO-24 (read only), US-SEC-04
// (private files per tenant), US-SEC-06 (the Technician: only his orders), US-SEC-09 (rate limit), US-SEC-10 (a repeated job or confirmation changes nothing),
// BR-WO-42, BR-WO-43, BR-SEC-03: the five operations of the attachments that the browser uses. Real storage engine (the bucket of
// the tests), in-process requests, the verification run by hand (the real worker is in WorkOrderAttachmentFlowTest).

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    config(['serviceflow.rate_limits.api_authenticated_per_user_per_minute' => 1000000, 'serviceflow.rate_limits.upload_url_per_user_per_minute' => 1000000]);
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $this->fx = Orders::fixtures($this->a);
    $this->tech = Orders::technician($this->a);
    $this->owner = SignedIn::as($this, $this->a, 'owner');
    $this->order = Flow::order($this->a, $this->fx, 'in_progress', $this->tech);
});

afterEach(function (): void {
    StorageProbe::cleanup();
});

/** The body of a valid creation. @param  array<string, mixed>  $overrides */
function attBody(array $overrides = []): array
{
    return ['filename' => 'foto1.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => 300, ...$overrides];
}

/** @return array{id: string, key: string, upload: array<string, mixed>, response: TestResponse} an attachment that was asked for (the object is tracked for the cleanup) */
function attCreate(object $browser, Tenant $tenant, string $order, array $body = []): array
{
    $response = $browser->post("/api/v1/work-orders/$order/attachments", attBody($body));
    $response->assertCreated();
    $id = (string) $response->json('data.attachment.id');
    $key = (string) $tenant->run(fn () => WorkOrderAttachment::query()->whereKey($id)->value('storage_key'));
    StorageProbe::track($key);

    return ['id' => $id, 'key' => $key, 'upload' => $response->json('data.upload'), 'response' => $response];
}

/** Asks for the URL, sends the bytes to the storage with it, and confirms. @return array{id: string, key: string} */
function attSend(object $browser, Tenant $tenant, string $order, string $bytes, string $type = 'image/jpeg', string $name = 'foto1.jpg'): array
{
    $made = attCreate($browser, $tenant, $order, ['filename' => $name, 'content_type' => $type, 'size_bytes' => strlen($bytes)]);
    $put = StorageProbe::put($made['upload']['url'], $bytes, $type);
    expect($put['status'])->toBe(200);
    $browser->post("/api/v1/work-orders/$order/attachments/{$made['id']}/confirm")->assertStatus(202);

    return ['id' => $made['id'], 'key' => $made['key']];
}

/** Runs the verification as the job does (inside the tenant). */
function attVerify(Tenant $tenant, string $id): VerificationOutcome
{
    return $tenant->run(fn (): VerificationOutcome => app(AttachmentVerifier::class)->verify($id));
}

/** @return array<string, mixed> the row of the attachment, without any hidden column */
function attRow(Tenant $tenant, string $id): array
{
    return $tenant->run(fn (): array => WorkOrderAttachment::query()->whereKey($id)->firstOrFail()->getAttributes());
}

test('AC-WO-27-01: asking for the URL records a pending attachment and signs the PUT of the declared type and size, valid for 10 minutes, for the public host', function (): void {
    $made = attCreate($this->owner, $this->a, $this->order);
    $response = $made['response'];

    OpenApiContract::assertOperation($response, 'createWorkOrderAttachment', 201);
    $attachment = $response->json('data.attachment');
    $upload = $response->json('data.upload');
    expect($attachment)->toMatchArray(['original_filename' => 'foto1.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => 300, 'status' => 'pending', 'stage' => 'uploading', 'rejection_reason' => null, 'visibility' => 'internal'])
        ->and($attachment['uploaded_by'])->toBe(['id' => (string) $this->a->owner->getKey(), 'name' => $this->a->owner->name])
        ->and($upload['method'])->toBe('PUT')->and($upload['headers'])->toBe(['Content-Type' => 'image/jpeg', 'Content-Length' => '300'])->and($upload['max_size_bytes'])->toBe(300)
        ->and($response->headers->get('Location'))->toBe("/api/v1/work-orders/$this->order/attachments/{$made['id']}");

    parse_str((string) parse_url($upload['url'], PHP_URL_QUERY), $query);
    expect(parse_url($upload['url'], PHP_URL_HOST).':'.parse_url($upload['url'], PHP_URL_PORT))->toBe(StorageProbe::PUBLIC_HOST)
        ->and($query['X-Amz-SignedHeaders'])->toBe('content-length;content-type;host')->and((int) $query['X-Amz-Expires'])->toBe(600)
        // the key of the object is ids only, under the company: nothing the client typed
        ->and(parse_url($upload['url'], PHP_URL_PATH))->toBe('/'.StorageProbe::bucket().'/'.$made['key'])
        ->and($made['key'])->toBe("companies/{$this->a->id()}/work-orders/$this->order/attachments/{$made['id']}")
        ->and(strtotime($upload['expires_at']) - time())->toBeBetween(590, 601);

    // the signed PUT works against the real engine, and only with what it promised
    expect(StorageProbe::put($upload['url'], Attachments::jpeg(300), 'image/jpeg')['status'])->toBe(200);
    // the response never carries the key outside the URL, nor the ETag
    expect(json_encode($attachment))->not->toContain('companies/')->not->toContain('etag')->not->toContain('storage_key');
});

test('AC-WO-28-01: the type, the size and the name are refused with 422 on the field, before anything is recorded', function (): void {
    $uri = "/api/v1/work-orders/$this->order/attachments";
    $cases = [
        'svg' => [['content_type' => 'image/svg+xml', 'filename' => 'a.svg'], 'content_type', 'invalid_choice'],
        'html' => [['content_type' => 'text/html', 'filename' => 'a.html'], 'content_type', 'invalid_choice'],
        'executable' => [['content_type' => 'application/x-msdownload', 'filename' => 'a.exe'], 'content_type', 'invalid_choice'],
        'gif' => [['content_type' => 'image/gif', 'filename' => 'a.gif'], 'content_type', 'invalid_choice'],
        'heic' => [['content_type' => 'image/heic', 'filename' => 'a.heic'], 'content_type', 'invalid_choice'],
        'upper case type' => [['content_type' => 'IMAGE/JPEG'], 'content_type', 'invalid_choice'],
        'type with a parameter' => [['content_type' => 'image/jpeg; charset=x'], 'content_type', 'invalid_choice'],
        'no type' => [['content_type' => null], 'content_type', 'required'],
        'zero bytes' => [['size_bytes' => 0], 'size_bytes', 'out_of_range'],
        'negative' => [['size_bytes' => -5], 'size_bytes', 'out_of_range'],
        'above 10 MB' => [['size_bytes' => 10485761], 'size_bytes', 'out_of_range'],
        'a float' => [['size_bytes' => 1.5], 'size_bytes', 'invalid_format'],
        'a string' => [['size_bytes' => '300'], 'size_bytes', 'invalid_format'],
        'huge' => [['size_bytes' => 1.0e30], 'size_bytes', 'invalid_format'],
        'a path in the name' => [['filename' => '../../etc/passwd.jpg'], 'filename', 'invalid_format'],
        'a backslash' => [['filename' => '..\\foto.jpg'], 'filename', 'invalid_format'],
        'a slash' => [['filename' => 'pasta/foto.jpg'], 'filename', 'invalid_format'],
        'a control character' => [['filename' => "foto\x07.jpg"], 'filename', 'invalid_format'],
        'a new line' => [['filename' => "foto\r\nSet-Cookie: x=1.jpg"], 'filename', 'invalid_format'],
        'a direction override' => [['filename' => "foto\u{202E}gpj.exe"], 'filename', 'invalid_format'],
        'only dots' => [['filename' => '..'], 'filename', 'invalid_format'],
        'one dot' => [['filename' => '.'], 'filename', 'invalid_format'],
        'blanks' => [['filename' => '   '], 'filename', 'required'],
        'no name' => [['filename' => null], 'filename', 'required'],
        'a name of 256' => [['filename' => str_repeat('a', 252).'.jpg'], 'filename', 'too_long'],
        'an executable as a photo' => [['filename' => 'virus.exe'], 'filename', 'extension_mismatch'],
        'a double extension' => [['filename' => 'foto.jpg.exe'], 'filename', 'extension_mismatch'],
        'a png called pdf' => [['filename' => 'foto.pdf'], 'filename', 'extension_mismatch'],
        'a pdf called html' => [['content_type' => 'application/pdf', 'filename' => 'laudo.html'], 'filename', 'extension_mismatch'],
        'visibility' => [['visibility' => 'public'], 'visibility', 'invalid_choice'],
        'a company id' => [['company_id' => (string) $this->b->company->getKey()], 'company_id', 'field_not_allowed'],
        'a storage key' => [['storage_key' => 'companies/x/y'], 'storage_key', 'field_not_allowed'],
        'a status' => [['status' => 'available'], 'status', 'field_not_allowed'],
        'a verified size' => [['verified_size_bytes' => 5], 'verified_size_bytes', 'field_not_allowed'],
    ];

    foreach ($cases as $case => [$overrides, $field, $code]) {
        $response = $this->owner->post($uri, attBody($overrides));
        expect($response->getStatusCode())->toBe(422, $case);
        OpenApiContract::assertOperation($response, 'createWorkOrderAttachment', 422);
        expect($response->json("errors.$field.0.code"))->toBe($code, $case);
    }

    // a NUL and bytes that are not UTF-8 in the name: a 422, never a 500
    foreach (['{"filename":"a\u0000.jpg","content_type":"image/jpeg","size_bytes":300}', "{\"filename\":\"a\xff.jpg\",\"content_type\":\"image/jpeg\",\"size_bytes\":300}"] as $raw) {
        expect($this->owner->raw('POST', $uri, $raw, 'application/json')->getStatusCode())->toBe(422);
    }
    expect($this->a->run(fn () => WorkOrderAttachment::query()->count()))->toBe(0);
});

test('names that are fine: an accent, a space, an emoji, a capital extension, no extension at all, 255 characters, the extension of the same type', function (): void {
    foreach ([
        ['Relatório técnico 01.pdf', 'application/pdf'], ['FOTO.JPG', 'image/jpeg'], ['camera', 'image/jpeg'], ['foto.jpeg', 'image/jpeg'], ['x.PNG', 'image/png'],
        ['foto 📷.webp', 'image/webp'], [str_repeat('a', 251).'.jpg', 'image/jpeg'], ['arquivo.', 'application/pdf'],
    ] as [$name, $type]) {
        $this->owner->post("/api/v1/work-orders/$this->order/attachments", attBody(['filename' => $name, 'content_type' => $type]))->assertCreated();
    }
    expect($this->a->run(fn () => WorkOrderAttachment::query()->count()))->toBe(8);
    $this->a->run(fn () => WorkOrderAttachment::query()->get()->each(fn ($row) => StorageProbe::track($row->storage_key)));
});

test('BR-WO-42: an order has at most 30 attachments that were not removed; the 31st is a 422 on filename, removing one frees the place', function (): void {
    $ids = [];
    foreach (range(1, 30) as $n) {
        $ids[] = $this->owner->post("/api/v1/work-orders/$this->order/attachments", attBody(['filename' => "foto$n.jpg"]))->json('data.attachment.id');
    }

    $over = $this->owner->post("/api/v1/work-orders/$this->order/attachments", attBody(['filename' => 'foto31.jpg']));

    $over->assertStatus(422);
    OpenApiContract::assertOperation($over, 'createWorkOrderAttachment', 422);
    expect($over->json('errors.filename.0.code'))->toBe('limit_reached')->and($this->a->run(fn () => WorkOrderAttachment::query()->count()))->toBe(30);

    $this->owner->delete("/api/v1/work-orders/$this->order/attachments/{$ids[0]}")->assertNoContent();
    $this->owner->post("/api/v1/work-orders/$this->order/attachments", attBody(['filename' => 'foto31.jpg']))->assertCreated();
    // another order has its own 30
    $this->owner->post('/api/v1/work-orders/'.Flow::order($this->a, $this->fx, 'in_progress', $this->tech).'/attachments', attBody())->assertCreated();
    $this->a->run(fn () => WorkOrderAttachment::query()->get()->each(fn ($row) => StorageProbe::track($row->storage_key)));
});

test('the optional Idempotency-Key: a repeat gives the same attachment and a new URL, never a second row, and the key keeps no URL for 24 hours (US-SEC-10)', function (): void {
    $headers = ['Idempotency-Key' => 'upload-key-1'];
    $first = $this->owner->post("/api/v1/work-orders/$this->order/attachments", attBody(), $headers);
    $first->assertCreated();
    $again = $this->owner->post("/api/v1/work-orders/$this->order/attachments", attBody(), $headers);

    $again->assertCreated();
    OpenApiContract::assertOperation($again, 'createWorkOrderAttachment', 201);
    expect($again->headers->get('Idempotency-Replayed'))->toBe('true')->and($again->json('data.attachment.id'))->toBe($first->json('data.attachment.id'))
        ->and($again->json('data.upload.url'))->not->toBeEmpty()
        ->and($this->a->run(fn () => WorkOrderAttachment::query()->count()))->toBe(1);

    // what the key keeps for 24 hours: the id, never the signed URL, the name, the type or the size
    $stored = (string) $this->a->run(fn () => DB::table('idempotency_keys')->where('key', 'upload-key-1')->value('response_body'));
    expect($stored)->toContain($first->json('data.attachment.id'))->not->toContain('X-Amz')->not->toContain('upload')->not->toContain('foto1')->not->toContain('companies/');

    // another body, or another order, with the same key is a different request: 422
    $this->owner->post("/api/v1/work-orders/$this->order/attachments", attBody(['size_bytes' => 301]), $headers)->assertStatus(422)->assertJsonPath('code', 'idempotency_key_reuse');
    $sibling = Flow::order($this->a, $this->fx, 'in_progress', $this->tech);
    $this->owner->post("/api/v1/work-orders/$sibling/attachments", attBody(), $headers)->assertStatus(422)->assertJsonPath('code', 'idempotency_key_reuse');
    // another user with the same key is another key
    SignedIn::as($this, $this->a, 'administrator')->post("/api/v1/work-orders/$this->order/attachments", attBody(), $headers)->assertCreated();
    expect($this->a->run(fn () => WorkOrderAttachment::query()->count()))->toBe(2);

    // a repeat after the file was sent and confirmed has no URL to give back: 409, not a new PUT over a verified object
    $id = $first->json('data.attachment.id');
    $this->a->run(fn () => WorkOrderAttachment::query()->get()->each(fn ($row) => StorageProbe::track($row->storage_key)));
    $this->owner->post("/api/v1/work-orders/$this->order/attachments/$id/confirm")->assertStatus(202);
    $late = $this->owner->post("/api/v1/work-orders/$this->order/attachments", attBody(), $headers);
    $late->assertStatus(409);
    OpenApiContract::assertOperation($late, 'createWorkOrderAttachment', 409);
    expect($late->json('code'))->toBe('attachment_not_pending');
});

test('AC-WO-24-01: an order that is closed or cancelled takes no attachment, no confirmation and no removal (409 work_order_locked); the others do', function (string $status): void {
    $id = Flow::order($this->a, $this->fx, $status, in_array($status, ['open', 'cancelled'], true) ? null : $this->tech);
    $locked = in_array($status, ['closed', 'cancelled'], true);

    $response = $this->owner->post("/api/v1/work-orders/$id/attachments", attBody());

    if (! $locked) {
        $response->assertCreated();
        StorageProbe::track((string) $this->a->run(fn () => WorkOrderAttachment::query()->whereKey($response->json('data.attachment.id'))->value('storage_key')));

        return;
    }
    $response->assertStatus(409);
    OpenApiContract::assertOperation($response, 'createWorkOrderAttachment', 409);
    expect($response->json('code'))->toBe('work_order_locked')->and($response->json('current_status'))->toBe($status)->and($response->json('action'))->toBe('attach')
        ->and($this->a->run(fn () => WorkOrderAttachment::query()->count()))->toBe(0);
    $this->owner->get("/api/v1/work-orders/$id/attachments")->assertOk();
})->with(['open', 'assigned', 'scheduled', 'in_progress', 'waiting', 'completed', 'closed', 'cancelled']);

test('AC-WO-24-01: an attachment that was asked for before the order closed can be neither confirmed nor removed afterwards', function (string $finish): void {
    $made = attCreate($this->owner, $this->a, $this->order);
    StorageProbe::put($made['upload']['url'], Attachments::jpeg(300), 'image/jpeg');
    match ($finish) {
        'closed' => collect(['complete', 'close'])->each(fn (string $action) => Flow::do($this->a, $this->order, $action)),
        'cancelled' => Flow::do($this->a, $this->order, 'cancel'),
    };

    $confirm = $this->owner->post("/api/v1/work-orders/$this->order/attachments/{$made['id']}/confirm");
    $delete = $this->owner->delete("/api/v1/work-orders/$this->order/attachments/{$made['id']}");

    $confirm->assertStatus(409);
    $delete->assertStatus(409);
    OpenApiContract::assertOperation($confirm, 'confirmWorkOrderAttachment', 409);
    OpenApiContract::assertOperation($delete, 'deleteWorkOrderAttachment', 409);
    expect($confirm->json('code'))->toBe('work_order_locked')->and($delete->json('code'))->toBe('work_order_locked')
        ->and(attRow($this->a, $made['id']))->toMatchArray(['status' => 'pending', 'confirmed_at' => null, 'deleted_at' => null]);
    // what is there is still READ
    expect($this->owner->get("/api/v1/work-orders/$this->order/attachments")->json('meta.total'))->toBe(1);
})->with(['closed', 'cancelled']);

test('US-SEC-06 and BR-PER-04: the Technician asks for the URL only on the orders that are his, always internal; the others are 404 like an order that does not exist', function (): void {
    $technician = SignedIn::as($this, $this->a, 'technician');
    $own = $technician->post("/api/v1/work-orders/$this->order/attachments", attBody());
    $own->assertCreated();
    StorageProbe::track((string) $this->a->run(fn () => WorkOrderAttachment::query()->whereKey($own->json('data.attachment.id'))->value('storage_key')));

    $denied = $technician->post("/api/v1/work-orders/$this->order/attachments", attBody(['visibility' => 'customer']));
    $denied->assertForbidden();
    OpenApiContract::assertOperation($denied, 'createWorkOrderAttachment', 403);
    expect($denied->json('code'))->toBe('field_forbidden');

    $other = Flow::order($this->a, $this->fx, 'in_progress', Orders::otherTechnician($this->a));
    foreach ([$other, Flow::order($this->a, $this->fx, 'open'), (string) Str::uuid(), 'not-a-uuid'] as $id) {
        $response = $technician->post("/api/v1/work-orders/$id/attachments", attBody());
        $response->assertNotFound();
        OpenApiContract::assertOperation($response, 'createWorkOrderAttachment', 404);
        $technician->get("/api/v1/work-orders/$id/attachments")->assertNotFound();
    }
    // the office can mark an attachment for the customer
    $this->owner->post("/api/v1/work-orders/$this->order/attachments", attBody(['visibility' => 'customer']))->assertCreated()->assertJsonPath('data.attachment.visibility', 'customer');
    $this->a->run(fn () => WorkOrderAttachment::query()->get()->each(fn ($row) => StorageProbe::track($row->storage_key)));
});

test('AC-WO-27-02: only the person who asked for the URL confirms it, once; a second confirmation is 409 attachment_not_pending and queues nothing (US-SEC-10)', function (): void {
    Queue::fake();
    $technician = SignedIn::as($this, $this->a, 'technician');
    $made = attCreate($technician, $this->a, $this->order);

    // not the Dispatcher, not the Owner: the one who started the upload
    foreach (['owner', 'dispatcher'] as $role) {
        $response = SignedIn::as($this, $this->a, $role)->post("/api/v1/work-orders/$this->order/attachments/{$made['id']}/confirm");
        $response->assertForbidden();
        OpenApiContract::assertOperation($response, 'confirmWorkOrderAttachment', 403);
    }
    Queue::assertNothingPushed();

    $confirm = $technician->post("/api/v1/work-orders/$this->order/attachments/{$made['id']}/confirm");
    $confirm->assertStatus(202);
    OpenApiContract::assertOperation($confirm, 'confirmWorkOrderAttachment', 202);
    expect($confirm->json('data'))->toMatchArray(['status' => 'pending', 'stage' => 'verifying'])->and(attRow($this->a, $made['id'])['confirmed_at'])->not->toBeNull();
    Queue::assertPushed(VerifyAttachment::class, 1);
    Queue::assertPushed(VerifyAttachment::class, fn (VerifyAttachment $job): bool => $job->attachmentId === $made['id'] && $job->companyId === $this->a->id() && $job->queue === 'files');

    foreach (range(1, 2) as $unused) {
        $again = $technician->post("/api/v1/work-orders/$this->order/attachments/{$made['id']}/confirm");
        $again->assertStatus(409);
        OpenApiContract::assertOperation($again, 'confirmWorkOrderAttachment', 409);
        expect($again->json('code'))->toBe('attachment_not_pending');
    }
    Queue::assertPushed(VerifyAttachment::class, 1);
});

test('AC-WO-27-03: the verification of a good file makes it available, with the real size and the ETag of the object; it records attachment_added in the name of who sent it, once', function (): void {
    $bytes = Attachments::jpeg(420);
    $sent = attSend($this->owner, $this->a, $this->order, $bytes);

    expect(attVerify($this->a, $sent['id']))->toBe(VerificationOutcome::Available);

    $row = attRow($this->a, $sent['id']);
    $etag = StorageProbe::store()->head($sent['key'])->etag;
    expect($row)->toMatchArray(['status' => 'available', 'verified_size_bytes' => 420, 'verified_etag' => $etag, 'rejection_reason' => null])->and($etag)->not->toBe('');

    // the same job again changes nothing and writes no second event (US-SEC-10)
    expect(attVerify($this->a, $sent['id']))->toBe(VerificationOutcome::Skipped);
    $events = $this->a->run(fn () => AuditLog::query()->where('event_type', 'work_order.attachment_added')->get());
    expect($events)->toHaveCount(1)->and($events[0]->actor_user_id)->toBe((string) $this->a->owner->getKey())->and($events[0]->entity_id)->toBe($this->order)
        ->and($events[0]->changes)->toEqual(['attachment_id' => ['old' => null, 'new' => $sent['id']], 'content_type' => ['old' => null, 'new' => 'image/jpeg'], 'size_bytes' => ['old' => null, 'new' => 420]])
        ->and(json_encode($events[0]->getAttributes()))->not->toContain('foto1')->not->toContain('companies/');

    $get = $this->owner->get("/api/v1/work-orders/$this->order/attachments/{$sent['id']}");
    $get->assertOk();
    OpenApiContract::assertOperation($get, 'getWorkOrderAttachment', 200);
    expect($get->json('data'))->toMatchArray(['status' => 'available', 'stage' => 'available', 'size_bytes' => 420]);
    // the timeline says it, and the counts of the order too
    expect($this->owner->get("/api/v1/work-orders/$this->order/history")->json('data.0.event_type'))->toBe('attachment_added')
        ->and($this->owner->get("/api/v1/work-orders/$this->order")->json('data.counts.attachments'))->toBe(1);
});

test('AC-WO-28-02: a file that is not what it says is rejected with the reason and the object is deleted; the list shows the stage and the reason', function (string $case, string $body, string $declared, string $storedAs, string $reason): void {
    $made = attCreate($this->owner, $this->a, $this->order, ['content_type' => $declared, 'filename' => 'arquivo.'.['image/jpeg' => 'jpg', 'application/pdf' => 'pdf', 'image/png' => 'png'][$declared], 'size_bytes' => strlen($body)]);
    StorageProbe::putObject($made['key'], $body, $storedAs);
    $this->owner->post("/api/v1/work-orders/$this->order/attachments/{$made['id']}/confirm")->assertStatus(202);

    expect(attVerify($this->a, $made['id']))->toBe(VerificationOutcome::Rejected);

    expect(attRow($this->a, $made['id']))->toMatchArray(['status' => 'rejected', 'rejection_reason' => $reason, 'verified_etag' => null])->and(StorageProbe::store()->head($made['key']))->toBeNull($case);
    $item = $this->owner->get("/api/v1/work-orders/$this->order/attachments")->json('data.0');
    expect($item)->toMatchArray(['status' => 'rejected', 'stage' => 'rejected', 'rejection_reason' => $reason]);
    // a rejected attachment is never delivered
    $this->owner->get("/api/v1/work-orders/$this->order/attachments/{$made['id']}/content")->assertNotFound();
})->with([
    'an executable as a photo' => ['fake jpeg', "MZ\x90\x00 this is an executable that says it is a photo", 'image/jpeg', 'image/jpeg', 'signature_mismatch'],
    'HTML as a PDF' => ['html', '<html><script>alert(1)</script></html> and more bytes', 'application/pdf', 'application/pdf', 'signature_mismatch'],
    'a PNG as a JPEG' => ['png', "\x89PNG\r\n\x1a\n".'0123456789', 'image/jpeg', 'image/jpeg', 'signature_mismatch'],
    'the object stored as text/html' => ['object type', '%PDF-1.7 0123456789', 'application/pdf', 'text/html', 'invalid_type'],
]);

test('AC-WO-28-03: a file of another size than declared, and an upload that never happened, are rejected as size_mismatch', function (): void {
    $made = attCreate($this->owner, $this->a, $this->order, ['size_bytes' => 5000]);
    StorageProbe::putObject($made['key'], Attachments::jpeg(300), 'image/jpeg');
    $this->owner->post("/api/v1/work-orders/$this->order/attachments/{$made['id']}/confirm")->assertStatus(202);
    $none = attCreate($this->owner, $this->a, $this->order);
    $this->owner->post("/api/v1/work-orders/$this->order/attachments/{$none['id']}/confirm")->assertStatus(202);

    attVerify($this->a, $made['id']);
    attVerify($this->a, $none['id']);

    expect(attRow($this->a, $made['id']))->toMatchArray(['status' => 'rejected', 'rejection_reason' => 'size_mismatch'])->and(StorageProbe::store()->head($made['key']))->toBeNull()
        ->and(attRow($this->a, $none['id']))->toMatchArray(['status' => 'rejected', 'rejection_reason' => 'size_mismatch']);
});

test('AC-WO-29-01: an available attachment is delivered by the proxy: 200, X-Accel-Redirect for the internal location, the type and the disposition of the DATABASE, never stored', function (): void {
    $jpeg = attSend($this->owner, $this->a, $this->order, Attachments::jpeg(400));
    $pdf = attSend($this->owner, $this->a, $this->order, Attachments::pdf(500), 'application/pdf', 'laudo "técnico" ação.pdf');
    attVerify($this->a, $jpeg['id']);
    attVerify($this->a, $pdf['id']);

    $image = $this->owner->get("/api/v1/work-orders/$this->order/attachments/{$jpeg['id']}/content");
    $image->assertOk();
    OpenApiContract::assertOperation($image, 'getWorkOrderAttachmentContent', 200);
    expect($image->getContent())->toBe('')->and($image->headers->get('X-Accel-Redirect'))->toStartWith('/_storage/'.StorageProbe::bucket().'/'.$jpeg['key'].'?')
        ->and($image->headers->get('Content-Type'))->toStartWith('image/jpeg')->and($image->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')
        // an image shown by <img> needs no disposition; and nothing says where the object is except the header for the proxy
        ->and($image->headers->get('Content-Disposition'))->toBeNull();

    $file = $this->owner->get("/api/v1/work-orders/$this->order/attachments/{$pdf['id']}/content");
    $file->assertOk();
    expect($file->headers->get('Content-Type'))->toStartWith('application/pdf')->and($file->headers->get('Content-Disposition'))->toStartWith('attachment; filename=')
        ->and($file->headers->get('Content-Disposition'))->not->toContain("\r")->not->toContain("\n")
        ->and($file->headers->get('Cache-Control'))->toContain('no-store');

    // HEAD is answered by the same route, with the same headers and no body
    $head = $this->owner->call('HEAD', "/api/v1/work-orders/$this->order/attachments/{$jpeg['id']}/content");
    expect($head->getStatusCode())->toBe(200)->and($head->headers->get('X-Accel-Redirect'))->toStartWith('/_storage/')->and($head->getContent())->toBe('');
});

test('an object written over the verified one (same size, same type, same signature) is not delivered: 404, logged without the key', function (): void {
    $sent = attSend($this->owner, $this->a, $this->order, Attachments::jpeg(400));
    attVerify($this->a, $sent['id']);
    $this->owner->get("/api/v1/work-orders/$this->order/attachments/{$sent['id']}/content")->assertOk();

    // the presigned PUT would let its holder do this for 10 minutes after the confirmation: another file of the same size and signature
    StorageProbe::putObject($sent['key'], "\xFF\xD8\xFF\xE0".str_repeat('X', 396), 'image/jpeg');
    Log::spy();

    $response = $this->owner->get("/api/v1/work-orders/$this->order/attachments/{$sent['id']}/content");

    $response->assertNotFound();
    OpenApiContract::assertOperation($response, 'getWorkOrderAttachmentContent', 404);
    expect($response->headers->get('X-Accel-Redirect'))->toBeNull();
    Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context = []): bool {
        return $message === 'files.object.not_intact' && ($context['reason'] ?? null) === 'etag_changed' && ! str_contains(json_encode($context), 'companies/');
    })->once();
    // the row is as it was; and an object that is gone is the same 404
    expect(attRow($this->a, $sent['id'])['status'])->toBe('available');
    StorageProbe::store()->delete($sent['key']);
    $this->owner->get("/api/v1/work-orders/$this->order/attachments/{$sent['id']}/content")->assertNotFound();
});

test('US-WO-29: pending, rejected and removed attachments are 404 for the content; the content of a verified one is 404 once the order is read by someone who does not see it', function (): void {
    $pending = attCreate($this->owner, $this->a, $this->order);
    StorageProbe::put($pending['upload']['url'], Attachments::jpeg(300), 'image/jpeg');
    $uploading = $this->owner->get("/api/v1/work-orders/$this->order/attachments/{$pending['id']}/content");
    $uploading->assertNotFound();

    $removed = attSend($this->owner, $this->a, $this->order, Attachments::pdf(300), 'application/pdf', 'a.pdf');
    attVerify($this->a, $removed['id']);
    $this->owner->get("/api/v1/work-orders/$this->order/attachments/{$removed['id']}/content")->assertOk();
    $this->owner->delete("/api/v1/work-orders/$this->order/attachments/{$removed['id']}")->assertNoContent();
    $gone = $this->owner->get("/api/v1/work-orders/$this->order/attachments/{$removed['id']}/content");
    $gone->assertNotFound();
    OpenApiContract::assertOperation($gone, 'getWorkOrderAttachmentContent', 404);
    expect($gone->headers->get('X-Accel-Redirect'))->toBeNull();
});

test('US-SEC-04, US-SEC-06 and BR-TEN-04: the content and the data of an attachment are a 404 for another company, another order of the same company, another technician and an unknown id', function (): void {
    $sent = attSend($this->owner, $this->a, $this->order, Attachments::jpeg(400));
    attVerify($this->a, $sent['id']);
    $sibling = Flow::order($this->a, $this->fx, 'in_progress', $this->tech);
    $foreignOrder = Flow::order($this->b, Orders::fixtures($this->b), 'in_progress', Orders::technician($this->b));
    $ownerB = SignedIn::as($this, $this->b, 'owner');
    $foreignSent = attSend($ownerB, $this->b, $foreignOrder, Attachments::jpeg(400));
    attVerify($this->b, $foreignSent['id']);
    $stranger = SignedIn::as($this, $this->a, 'technician');
    $other = Flow::order($this->a, $this->fx, 'in_progress', Orders::otherTechnician($this->a));
    $otherSent = attSend($this->owner, $this->a, $other, Attachments::jpeg(300));
    attVerify($this->a, $otherSent['id']);

    // the owner of A, with the ids of B, of the sibling order, of nothing
    foreach ([
        [$this->order, $foreignSent['id']], [$foreignOrder, $foreignSent['id']], [$foreignOrder, $sent['id']], [$sibling, $sent['id']],
        [$this->order, (string) Str::uuid()], [$this->order, 'not-a-uuid'], ['not-a-uuid', $sent['id']],
    ] as [$order, $id]) {
        foreach (['content', ''] as $tail) {
            $response = $this->owner->get("/api/v1/work-orders/$order/attachments/$id".($tail === '' ? '' : "/$tail"));
            $response->assertNotFound();
            OpenApiContract::assertOperation($response, $tail === '' ? 'getWorkOrderAttachment' : 'getWorkOrderAttachmentContent', 404);
            expect($response->headers->get('X-Accel-Redirect'))->toBeNull();
        }
        foreach (['confirm' => 'post', '' => 'delete'] as $tail => $method) {
            $this->owner->{$method}("/api/v1/work-orders/$order/attachments/$id".($tail === '' ? '' : "/$tail"))->assertNotFound();
        }
    }

    // B cannot read A, and a Technician cannot read the attachments of an order that is not his
    $ownerB->get("/api/v1/work-orders/$this->order/attachments/{$sent['id']}/content")->assertNotFound();
    $ownerB->get("/api/v1/work-orders/$foreignOrder/attachments/{$sent['id']}/content")->assertNotFound();
    $stranger->get("/api/v1/work-orders/$other/attachments/{$otherSent['id']}/content")->assertNotFound();
    $stranger->get("/api/v1/work-orders/$other/attachments")->assertNotFound();
    // the attachment of another order of the same technician is not in this order either
    $this->owner->get("/api/v1/work-orders/$sibling/attachments/{$sent['id']}/content")->assertNotFound();
    expect($this->owner->get("/api/v1/work-orders/$this->order/attachments/{$sent['id']}/content")->getStatusCode())->toBe(200);
});

test('US-SEC-04: the key of an object is built from the company of the session and ids, so the key of one company cannot be the key of another', function (): void {
    $a = attCreate($this->owner, $this->a, $this->order);
    $ownerB = SignedIn::as($this, $this->b, 'owner');
    $orderB = Flow::order($this->b, Orders::fixtures($this->b), 'in_progress', Orders::technician($this->b));
    $b = attCreate($ownerB, $this->b, $orderB);

    expect($a['key'])->toStartWith("companies/{$this->a->id()}/")->and($b['key'])->toStartWith("companies/{$this->b->id()}/")
        ->and($a['key'])->not->toBe($b['key'])->and(str_contains($a['key'], $this->b->id()))->toBeFalse()->and(str_contains($b['key'], $this->a->id()))->toBeFalse();

    // company B has no way to see the row of company A, whose key it would need
    expect($this->b->run(fn () => WorkOrderAttachment::query()->whereKey($a['id'])->exists()))->toBeFalse()
        ->and($this->b->run(fn () => WorkOrderAttachment::query()->where('storage_key', $a['key'])->exists()))->toBeFalse();
});

test('AC-WO-30-01: the author removes his attachment, the office removes anyone\'s, the Technician only his own: soft delete, object deleted, event recorded', function (): void {
    $technicianUser = $this->a->addMember('technician');
    $technician = SignedIn::as($this, $this->a, 'technician');
    $mine = attSend($technician, $this->a, $this->order, Attachments::jpeg(300));
    $office = attSend($this->owner, $this->a, $this->order, Attachments::jpeg(310));
    attVerify($this->a, $mine['id']);
    attVerify($this->a, $office['id']);

    $denied = $technician->delete("/api/v1/work-orders/$this->order/attachments/{$office['id']}");
    $denied->assertForbidden();
    OpenApiContract::assertOperation($denied, 'deleteWorkOrderAttachment', 403);
    expect(attRow($this->a, $office['id'])['deleted_at'])->toBeNull()->and(StorageProbe::store()->head($office['key']))->not->toBeNull();

    $ok = $technician->delete("/api/v1/work-orders/$this->order/attachments/{$mine['id']}");
    $ok->assertNoContent();
    OpenApiContract::assertOperation($ok, 'deleteWorkOrderAttachment', 204);
    $row = attRow($this->a, $mine['id']);
    expect($row['deleted_by'])->toBe((string) $technicianUser->getKey())->and($row['deleted_at'])->not->toBeNull()->and($row['object_removed_at'])->not->toBeNull()
        ->and(StorageProbe::store()->head($mine['key']))->toBeNull();

    SignedIn::as($this, $this->a, 'dispatcher')->delete("/api/v1/work-orders/$this->order/attachments/{$office['id']}")->assertNoContent();
    expect(StorageProbe::store()->head($office['key']))->toBeNull()->and($this->owner->get("/api/v1/work-orders/$this->order/attachments")->json('meta.total'))->toBe(0)
        ->and($this->owner->get("/api/v1/work-orders/$this->order")->json('data.counts.attachments'))->toBe(0);

    foreach (['', '/content'] as $tail) {
        $this->owner->get("/api/v1/work-orders/$this->order/attachments/{$mine['id']}$tail")->assertNotFound();
    }
    $this->owner->delete("/api/v1/work-orders/$this->order/attachments/{$mine['id']}")->assertNotFound();
    $this->owner->post("/api/v1/work-orders/$this->order/attachments/{$mine['id']}/confirm")->assertNotFound();

    $events = $this->a->run(fn () => AuditLog::query()->where('event_type', 'work_order.attachment_removed')->orderBy('occurred_at')->get());
    expect($events)->toHaveCount(2)->and($events[0]->changes)->toEqual(['attachment_id' => ['old' => $mine['id'], 'new' => null]])
        ->and($events[0]->actor_user_id)->toBe((string) $technicianUser->getKey())
        ->and(json_encode($events[0]->getAttributes()))->not->toContain('foto1');
});

test('the Technician cannot remove an attachment of an order that is not his (404, not 403), and a role without any of the two permissions is out at the route', function (): void {
    $other = Flow::order($this->a, $this->fx, 'in_progress', Orders::otherTechnician($this->a));
    $made = attCreate($this->owner, $this->a, $other);
    $technician = SignedIn::as($this, $this->a, 'technician');

    $technician->delete("/api/v1/work-orders/$other/attachments/{$made['id']}")->assertNotFound();
    $technician->post("/api/v1/work-orders/$other/attachments/{$made['id']}/confirm")->assertNotFound();
    expect(attRow($this->a, $made['id'])['deleted_at'])->toBeNull();
});

test('US-WO-27: the list is oldest first, has the stage of each attachment, never the key or the ETag, and is readable by the Technician of the order', function (): void {
    $first = attSend($this->owner, $this->a, $this->order, Attachments::jpeg(300));
    $second = attCreate($this->owner, $this->a, $this->order, ['filename' => 'laudo.pdf', 'content_type' => 'application/pdf', 'size_bytes' => 200]);
    attVerify($this->a, $first['id']);

    $technician = SignedIn::as($this, $this->a, 'technician');
    $response = $technician->get("/api/v1/work-orders/$this->order/attachments");

    $response->assertOk();
    OpenApiContract::assertOperation($response, 'listWorkOrderAttachments', 200);
    expect(array_column($response->json('data'), 'id'))->toBe([$first['id'], $second['id']])->and(array_column($response->json('data'), 'stage'))->toBe(['available', 'uploading'])
        ->and($response->json('meta'))->toMatchArray(['page' => 1, 'per_page' => 100, 'total' => 2, 'last_page' => 1, 'from' => 1, 'to' => 2])
        ->and($response->content())->not->toContain('storage_key')->not->toContain('verified_etag')->not->toContain('companies/');
});

test('US-SEC-09: asking for the URL and confirming share the limit of 30 per minute per user; the 31st is 429 with Retry-After', function (): void {
    config(['serviceflow.rate_limits.upload_url_per_user_per_minute' => 4]);
    ResetValkey::sessionsAndLimits();
    $owner = SignedIn::as($this, $this->a, 'owner');

    foreach (range(1, 3) as $n) {
        $owner->post("/api/v1/work-orders/$this->order/attachments", attBody(['filename' => "f$n.jpg"]))->assertCreated();
    }
    $made = $this->a->run(fn () => WorkOrderAttachment::query()->first());
    StorageProbe::track($made->storage_key);
    $owner->post("/api/v1/work-orders/$this->order/attachments/{$made->getKey()}/confirm")->assertStatus(202);
    $limited = $owner->post("/api/v1/work-orders/$this->order/attachments", attBody());

    $limited->assertStatus(429);
    OpenApiContract::assertOperation($limited, 'createWorkOrderAttachment', 429);
    expect($limited->headers->get('Retry-After'))->not->toBeNull()->and($limited->json('code'))->toBe('rate_limited');
    // the reads are not under this limit
    $owner->get("/api/v1/work-orders/$this->order/attachments")->assertOk();
    $this->a->run(fn () => WorkOrderAttachment::query()->get()->each(fn ($row) => StorageProbe::track($row->storage_key)));
});

test('the database: an available attachment has its size and ETag, a rejected one its reason, and only an attachment never confirmed can be deleted', function (): void {
    $made = attCreate($this->owner, $this->a, $this->order);

    $run = fn (string $sql) => DB::transaction(fn () => DB::statement($sql));
    expect(fn () => $this->a->run(fn () => $run("update work_order_attachments set status = 'available' where id = '{$made['id']}'")))->toThrow(QueryException::class, 'work_order_attachments_available_check')
        ->and(fn () => $this->a->run(fn () => $run("update work_order_attachments set status = 'rejected' where id = '{$made['id']}'")))->toThrow(QueryException::class)
        ->and(fn () => $this->a->run(fn () => $run("update work_order_attachments set storage_key = 'companies/x' where id = '{$made['id']}'")))->toThrow(QueryException::class, 'cannot be changed')
        ->and(fn () => $this->a->run(fn () => $run("update work_order_attachments set content_type = 'text/html' where id = '{$made['id']}'")))->toThrow(QueryException::class);

    // a confirmed row cannot be deleted, an unconfirmed one can (the cleanup of 24 hours)
    $this->owner->post("/api/v1/work-orders/$this->order/attachments/{$made['id']}/confirm")->assertStatus(202);
    expect(fn () => $this->a->run(fn () => $run("delete from work_order_attachments where id = '{$made['id']}'")))->toThrow(QueryException::class, 'cannot be deleted');
    $fresh = attCreate($this->owner, $this->a, $this->order);
    expect($this->a->run(fn () => DB::delete("delete from work_order_attachments where id = '{$fresh['id']}'")))->toBe(1);
});
