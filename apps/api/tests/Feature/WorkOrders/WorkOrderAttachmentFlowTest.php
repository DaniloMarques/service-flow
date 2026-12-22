<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Files\Jobs\VerifyAttachment;
use App\Modules\WorkOrders\Models\WorkOrderAttachment;
use Illuminate\Support\Facades\Redis;
use Tests\Support\Cleanup;
use Tests\Support\Files\Attachments;
use Tests\Support\Files\StorageProbe;
use Tests\Support\Flow;
use Tests\Support\OpenApiContract;
use Tests\Support\Orders;
use Tests\Support\QueueWorker;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// The whole upload as the browser lives it, with the REAL queue worker (its own process and connections) and the real storage engine: the URL, the PUT
// straight to the storage, the confirmation, the verification by the worker, the delivery, a file written over the verified one, the removal.
// Data is committed (no test transaction): the worker has to see it. Cleaned through sf_owner, like the other tests with a worker.

beforeEach(function (): void {
    ResetValkey::all();
    Cleanup::all();
    config(['serviceflow.rate_limits.api_authenticated_per_user_per_minute' => 1000000, 'serviceflow.rate_limits.upload_url_per_user_per_minute' => 1000000]);
});

afterEach(function (): void {
    ResetValkey::all();
    StorageProbe::cleanup();
    Cleanup::all();
});

test('US-WO-27 to 30: ask for the URL, PUT to the storage, confirm, the worker verifies, the content is delivered, a file written over it is not, the removal deletes the object', function (): void {
    $tenant = Tenants::create('Empresa A');
    $fixtures = Orders::fixtures($tenant);
    $technicianProfile = Orders::technician($tenant);
    $order = Flow::order($tenant, $fixtures, 'in_progress', $technicianProfile);
    $technician = SignedIn::as($this, $tenant, 'technician');
    $bytes = Attachments::jpeg(500);

    $created = $technician->post("/api/v1/work-orders/$order/attachments", ['filename' => 'foto.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => 500]);
    $created->assertCreated();
    $id = $created->json('data.attachment.id');
    $key = (string) $tenant->run(fn () => WorkOrderAttachment::query()->whereKey($id)->value('storage_key'));
    StorageProbe::track($key);

    expect(StorageProbe::put($created->json('data.upload.url'), $bytes, 'image/jpeg')['status'])->toBe(200);
    $confirm = $technician->post("/api/v1/work-orders/$order/attachments/$id/confirm");
    $confirm->assertStatus(202);
    OpenApiContract::assertOperation($confirm, 'confirmWorkOrderAttachment', 202);
    expect($confirm->json('data.stage'))->toBe('verifying')->and(Redis::connection('queue')->llen('queues:files'))->toBeGreaterThanOrEqual(1);

    $worker = (new QueueWorker)->start(stopWhenEmpty: true, queues: 'files');
    $output = $worker->finish();

    $get = $technician->get("/api/v1/work-orders/$order/attachments/$id");
    expect($output)->toContain('VerifyAttachment')->not->toContain('FAIL')->and($get->json('data.stage'))->toBe('available')->and($get->json('data.size_bytes'))->toBe(500);
    $delivered = $technician->get("/api/v1/work-orders/$order/attachments/$id/content");
    $delivered->assertOk();
    expect($delivered->headers->get('X-Accel-Redirect'))->toStartWith('/_storage/');

    // written over after the check (the URL still lives): the same bytes' length, another object
    StorageProbe::putObject($key, "\xFF\xD8\xFF\xE0".str_repeat('Z', 496), 'image/jpeg');
    $technician->get("/api/v1/work-orders/$order/attachments/$id/content")->assertNotFound();

    $technician->delete("/api/v1/work-orders/$order/attachments/$id")->assertNoContent();
    expect(StorageProbe::store()->head($key))->toBeNull();
});

test('US-SEC-10: a verification queued twice (the job is delivered again) leaves one result and one event', function (): void {
    $tenant = Tenants::create('Empresa A');
    $order = Flow::order($tenant, Orders::fixtures($tenant), 'in_progress', Orders::technician($tenant));
    $owner = SignedIn::as($this, $tenant, 'owner');
    $created = $owner->post("/api/v1/work-orders/$order/attachments", ['filename' => 'laudo.pdf', 'content_type' => 'application/pdf', 'size_bytes' => 300]);
    $id = $created->json('data.attachment.id');
    StorageProbe::track((string) $tenant->run(fn () => WorkOrderAttachment::query()->whereKey($id)->value('storage_key')));
    StorageProbe::put($created->json('data.upload.url'), Attachments::pdf(300), 'application/pdf');
    $owner->post("/api/v1/work-orders/$order/attachments/$id/confirm")->assertStatus(202);
    dispatch(new VerifyAttachment($tenant->id(), $id));

    (new QueueWorker)->start(stopWhenEmpty: true, queues: 'files')->finish();

    expect($owner->get("/api/v1/work-orders/$order/attachments/$id")->json('data.stage'))->toBe('available')
        ->and($tenant->run(fn () => AuditLog::query()->where('event_type', 'work_order.attachment_added')->count()))->toBe(1);
});
