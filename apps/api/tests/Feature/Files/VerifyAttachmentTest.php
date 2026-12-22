<?php

use App\Modules\Files\Attachments\AttachmentRepository;
use App\Modules\Files\Attachments\AttachmentVerifier;
use App\Modules\Files\Attachments\FileSignature;
use App\Modules\Files\Attachments\VerificationOutcome;
use App\Modules\Files\Jobs\VerifyAttachment;
use App\Modules\WorkOrders\Support\OrderAttachments;
use App\Support\Logging\RedactSensitiveContext;
use App\Support\Queue\QueueProfile;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Monolog\Level;
use Monolog\LogRecord;
use Tests\Support\Cleanup;
use Tests\Support\Files\Attachments;
use Tests\Support\Files\StorageProbe;
use Tests\Support\QueueWorker;
use Tests\Support\ResetValkey;
use Tests\Support\Tenant;
use Tests\Support\Tenants;
use Tests\Support\TestTables;

// VerifyAttachment reads the object (real size, content type, magic bytes) and DELETES the one that fails,
// whatever the presigned PUT allowed. Real storage engine, real queue worker process, real database with row level
// security. The attachment table of MVP does not exist yet: the rows live in `tests_attachments` (as the database tests
// did with tests_work_orders) behind the AttachmentRepository port, and the worker process resolves the same
// repository because it runs with FILES_POC_ROUTES on. An in memory fake could not be seen by the worker process.

beforeEach(function (): void {
    ResetValkey::all();
    Cleanup::all();
    TestTables::createAttachments();
    config(['serviceflow.files.poc_routes' => true]);
});

afterEach(function (): void {
    ResetValkey::all();
    StorageProbe::cleanup();
    Cleanup::all();
});

/** Runs the job in a real worker process and returns when the queue is empty. */
function runWorker(): string
{
    return (new QueueWorker(['FILES_POC_ROUTES' => 'true']))->start(stopWhenEmpty: true, queues: 'files')->finish();
}

function verifyJob(Tenant $tenant, string $id): VerifyAttachment
{
    return new VerifyAttachment($tenant->id(), $id, 'req-test');
}

test('the job runs in the files queue with the job profile and carries ids only', function (): void {
    $tenant = Tenants::create();
    $job = verifyJob($tenant, '01a28f98-224a-7b58-b6be-b94fd04fa8a5');

    expect($job->queue)->toBe('files')
        ->and($job->tries)->toBe(3)->and($job->timeout)->toBe(60)
        ->and($job->backoff())->toHaveCount(3)
        ->and(QueueProfile::baseBackoff('files'))->toBe([30, 120, 600])
        ->and($job->afterCommit)->toBeTrue()
        ->and(get_object_vars($job))->not->toHaveKey('storageKey')
        ->and(array_keys(get_object_vars($job)))->toContain('companyId', 'attachmentId', 'requestId');
});

test('a good PDF and a good JPEG become available, with the verified size', function (): void {
    $tenant = Tenants::create();
    $pdf = Attachments::make($tenant, Attachments::pdf(300), 'application/pdf', ['declared_size_bytes' => 300]);
    $jpeg = Attachments::make($tenant, Attachments::jpeg(500), 'image/jpeg', ['declared_size_bytes' => 500, 'content_type' => 'image/jpeg']);

    dispatch(verifyJob($tenant, $pdf['id']));
    dispatch(verifyJob($tenant, $jpeg['id']));
    $output = runWorker();

    expect(Attachments::row($tenant, $pdf['id']))->status->toBe('available')->verified_size_bytes->toBe(300)
        ->and(Attachments::row($tenant, $jpeg['id']))->status->toBe('available')->verified_size_bytes->toBe(500)
        ->and(StorageProbe::store()->head($pdf['key']))->not->toBeNull()
        ->and(StorageProbe::store()->head($jpeg['key']))->not->toBeNull()
        ->and($output)->toContain('VerifyAttachment')->and($output)->not->toContain('FAIL');
});

test('every failure deletes the object and rejects the row, with the reason', function (string $case, array $row, ?string $body, string $objectType, string $reason): void {
    $tenant = Tenants::create();
    $made = Attachments::make($tenant, $body, $objectType, $row + ['declared_size_bytes' => strlen((string) $body)]);
    if ($body !== null) {
        expect(StorageProbe::store()->head($made['key']))->not->toBeNull();
    }

    dispatch(verifyJob($tenant, $made['id']));
    runWorker();

    expect(Attachments::row($tenant, $made['id']))->status->toBe('rejected')->rejection_reason->toBe($reason)
        ->and(StorageProbe::store()->head($made['key']))->toBeNull($case);
})->with([
    'fake JPEG: an executable under a .jpg' => [
        'fake jpeg', ['content_type' => 'image/jpeg'], "MZ\x90\x00 this is an executable", 'image/jpeg', 'signature_mismatch',
    ],
    'HTML declared as a PDF' => [
        'html as pdf', [], '<html><script>alert(1)</script></html>', 'application/pdf', 'signature_mismatch',
    ],
    'a PNG declared as a JPEG' => [
        'png as jpeg', ['content_type' => 'image/jpeg'], "\x89PNG\r\n\x1a\n".str_repeat('p', 100), 'image/jpeg', 'signature_mismatch',
    ],
    'the object was stored as text/html although the row says PDF' => [
        'object type', [], '%PDF-1.7 '.str_repeat('a', 100), 'text/html', 'invalid_type',
    ],
    'a declared type outside the allowed four (SVG)' => [
        'svg', ['content_type' => 'image/svg+xml'], '<svg xmlns="http://www.w3.org/2000/svg"/>', 'image/svg+xml', 'invalid_type',
    ],
    'real size different from the declared one' => [
        'size mismatch', ['declared_size_bytes' => 5000], '%PDF-1.7 '.str_repeat('a', 100), 'application/pdf', 'size_mismatch',
    ],
    'nothing was uploaded' => [
        'no object', ['declared_size_bytes' => 1000], null, 'application/pdf', 'size_mismatch',
    ],
]);

test('an 11 MB object is rejected as too large and deleted, even though it is a valid PDF at the start', function (): void {
    $tenant = Tenants::create();
    $body = '%PDF-1.7 '.str_repeat('a', 11 * 1024 * 1024);
    $made = Attachments::make($tenant, $body, 'application/pdf', ['declared_size_bytes' => 1024]);

    dispatch(verifyJob($tenant, $made['id']));
    runWorker();

    expect(Attachments::row($tenant, $made['id']))->status->toBe('rejected')->rejection_reason->toBe('too_large')
        ->and(StorageProbe::store()->head($made['key']))->toBeNull();
});

test('independent of the signed PUT: a hostile upload through an unsigned (stock SDK) URL is killed by the job', function (): void {
    $tenant = Tenants::create();
    $key = 'companies/'.$tenant->id().'/work-orders/'.Str::uuid7().'/attachments/'.Str::uuid7();
    $client = StorageProbe::client();
    // The URL a developer gets from the framework: it signs only the host, so the engine accepts any type and size
    $url = (string) $client->createPresignedRequest(
        $client->getCommand('PutObject', ['Bucket' => StorageProbe::bucket(), 'Key' => $key]), '+10 minutes',
    )->getUri();
    $hostile = '<html><body><script>fetch("/api/v1/auth/me")</script></body></html>';

    expect(StorageProbe::put($url, $hostile, 'text/html', hostHeader: 'storage:8333')['status'])->toBe(200);
    StorageProbe::putObject($key, $hostile, 'text/html');

    $id = (string) Str::uuid7();
    $tenant->run(fn () => DB::table('tests_attachments')->insert([
        'id' => $id, 'company_id' => $tenant->id(), 'storage_key' => $key,
        'content_type' => 'image/jpeg', 'declared_size_bytes' => strlen($hostile), 'status' => 'pending',
    ]));

    dispatch(verifyJob($tenant, $id));
    runWorker();

    expect(Attachments::row($tenant, $id))->status->toBe('rejected')
        ->and(StorageProbe::store()->head($key))->toBeNull();
});

test('a job for a row that is not pending does nothing and leaves the object alone (idempotent by state)', function (): void {
    $tenant = Tenants::create();
    $done = Attachments::make($tenant, Attachments::pdf(300), 'application/pdf', ['declared_size_bytes' => 300, 'status' => 'available', 'verified_size_bytes' => 300]);
    $rejected = Attachments::make($tenant, '<html>', 'text/html', ['status' => 'rejected', 'rejection_reason' => 'signature_mismatch']);

    foreach ([$done, $rejected, $done] as $made) {
        dispatch(verifyJob($tenant, $made['id']));
    }
    runWorker();

    expect(Attachments::row($tenant, $done['id']))->status->toBe('available')
        ->and(StorageProbe::store()->head($done['key']))->not->toBeNull()
        ->and(Attachments::row($tenant, $rejected['id']))->status->toBe('rejected')
        // the object of a row decided before is not this job's business
        ->and(StorageProbe::store()->head($rejected['key']))->not->toBeNull();
});

test('tenant isolation: a job of company B cannot see, verify or delete the attachment of company A', function (): void {
    $a = Tenants::create('Empresa A');
    $b = Tenants::create('Empresa B');
    $hostile = Attachments::make($a, '<html>', 'text/html', ['declared_size_bytes' => 6]);

    // The job names B as its company and A's attachment id: row level security hides the row from B
    dispatch(verifyJob($b, $hostile['id']));
    // and two jobs of different companies in the same worker process do not mix
    $own = Attachments::make($b, Attachments::pdf(300), 'application/pdf', ['declared_size_bytes' => 300]);
    dispatch(verifyJob($b, $own['id']));
    $ownA = Attachments::make($a, '<html>', 'text/html', ['declared_size_bytes' => 6]);
    dispatch(verifyJob($a, $ownA['id']));
    runWorker();

    expect(Attachments::row($a, $hostile['id']))->status->toBe('pending')
        ->and(StorageProbe::store()->head($hostile['key']))->not->toBeNull()
        ->and(Attachments::row($b, $own['id']))->status->toBe('available')
        ->and(Attachments::row($a, $ownA['id']))->status->toBe('rejected')
        ->and(StorageProbe::store()->head($ownA['key']))->toBeNull()
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(Redis::connection('queue')->llen('queues:files'))->toBe(0);
});

test('the verifier alone (in process): outcomes and the signatures of the four types', function (): void {
    $tenant = Tenants::create();

    foreach ([
        ['image/jpeg', "\xFF\xD8\xFF\xDB".str_repeat('x', 100)],
        ['image/png', "\x89PNG\r\n\x1a\n".str_repeat('x', 100)],
        ['image/webp', 'RIFF'."\x10\x00\x00\x00".'WEBPVP8 '.str_repeat('x', 100)],
        ['application/pdf', '%PDF-1.4 '.str_repeat('x', 100)],
    ] as [$type, $body]) {
        $made = Attachments::make($tenant, $body, $type, ['content_type' => $type, 'declared_size_bytes' => strlen($body)]);
        $outcome = $tenant->run(fn () => app(AttachmentVerifier::class)->verify($made['id']));
        expect($outcome)->toBe(VerificationOutcome::Available, $type)
            ->and(FileSignature::detect(substr($body, 0, 16)))->toBe($type);
    }

    expect(FileSignature::detect('GIF89a'))->toBeNull()
        ->and(FileSignature::detect('RIFF....WAVE'))->toBeNull()
        ->and(FileSignature::detect(''))->toBeNull()
        ->and($tenant->run(fn () => app(AttachmentVerifier::class)->verify('01a28f98-224a-7b58-b6be-b94fd04fa8a5')))->toBe(VerificationOutcome::Skipped);
});

test('without the proof flag the repository is the one of the real table (work_order_attachments), never the proof table', function (): void {
    config(['serviceflow.files.poc_routes' => false]);

    expect(app(Container::class)->make(AttachmentRepository::class))->toBeInstanceOf(OrderAttachments::class);
});

test('logs carry neither the storage credentials, nor a signed URL, nor the key of an object', function (): void {
    $tenant = Tenants::create();
    $good = Attachments::make($tenant, Attachments::pdf(300), 'application/pdf', ['declared_size_bytes' => 300]);
    $bad = Attachments::make($tenant, '<html>', 'text/html', ['declared_size_bytes' => 6]);

    $lines = [];
    Log::listen(function ($event) use (&$lines): void {
        $lines[] = $event->level.' '.$event->message.' '.json_encode($event->context);
    });

    $upload = StorageProbe::store()->presignPut($good['key'], 'application/pdf', 300);
    foreach ([$good, $bad] as $made) {
        $tenant->run(fn () => verifyJob($tenant, $made['id'])->handle(app(AttachmentVerifier::class)));
    }

    $redacted = (new RedactSensitiveContext)(new LogRecord(
        new DateTimeImmutable, 'x', Level::Warning, 'probe',
        ['upload_url' => $upload->url, 'storage_key' => $good['key'], 'X-Amz-Signature' => 'abc', 'nested' => ['url' => 'http://x']],
    ))->context;

    $written = implode("\n", $lines);
    expect($lines)->not->toBeEmpty()
        ->and($written)->toContain('files.attachment.verified')
        ->and($written)->not->toContain((string) config('filesystems.disks.s3.secret'))
        ->and($written)->not->toContain('X-Amz-Signature=')
        ->and($written)->not->toContain('companies/'.$tenant->id())
        ->and($redacted)->toBe(['upload_url' => '[redacted]', 'storage_key' => '[redacted]', 'X-Amz-Signature' => '[redacted]', 'nested' => ['url' => '[redacted]']]);
});
