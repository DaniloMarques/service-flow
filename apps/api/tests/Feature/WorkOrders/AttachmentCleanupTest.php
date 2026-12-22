<?php

use App\Modules\Files\Jobs\VerifyAttachment;
use App\Modules\Files\Storage\StorageKey;
use App\Modules\WorkOrders\Jobs\CleanupCompanyAttachments;
use App\Modules\WorkOrders\Models\WorkOrderAttachment;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Files\Attachments;
use Tests\Support\Files\StorageProbe;
use Tests\Support\Flow;
use Tests\Support\Orders;
use Tests\Support\ResetValkey;
use Tests\Support\Tenant;
use Tests\Support\Tenants;

// BR-WO-42, data-model.md 5.3 step 5, async-cache-files.md: the cleanup of the attachments, with a FROZEN clock (frozen at the real now, so the objects the storage dates are as old as the test says) and the real storage engine. A row never
// confirmed is deleted after 24 hours with its object; a removed one whose object is still there loses it; a confirmed one that nobody decided is verified
// again; an object that no live row owns goes; and it all happens inside the tenant of the job, so the other company is never touched.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->now = CarbonImmutable::now('UTC')->startOfSecond();
    CarbonImmutable::setTestNow($this->now);
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $this->orderA = Flow::order($this->a, Orders::fixtures($this->a), 'in_progress', Orders::technician($this->a));
    $this->orderB = Flow::order($this->b, Orders::fixtures($this->b), 'in_progress', Orders::technician($this->b));
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    StorageProbe::cleanup();
});

/**
 * A row (and its object when `$body` is given) as it was `$ago` before the frozen now.
 *
 * @param  array<string, mixed>  $row
 * @return array{id: string, key: string}
 */
function cleanupRow(Tenant $tenant, string $order, array $row = [], ?string $body = null, ?CarbonImmutable $createdAt = null): array
{
    return $tenant->run(function () use ($tenant, $order, $row, $body, $createdAt): array {
        $id = (string) Str::uuid7();
        $key = app(StorageKey::class)->attachment($order, $id);
        StorageProbe::track($key);
        if ($body !== null) {
            StorageProbe::putObject($key, $body, 'image/jpeg');
        }
        WorkOrderAttachment::query()->forceCreate([
            'id' => $id, 'work_order_id' => $order, 'uploaded_by' => (string) $tenant->owner->getKey(), 'original_filename' => 'foto.jpg', 'content_type' => 'image/jpeg',
            'declared_size_bytes' => 300, 'storage_key' => $key, 'created_at' => $createdAt ?? CarbonImmutable::now(), ...$row,
        ]);

        return ['id' => $id, 'key' => $key];
    });
}

function cleanupRun(Tenant $tenant): void
{
    $tenant->run(fn () => app()->call([new CleanupCompanyAttachments($tenant->id()), 'handle']));
}

function cleanupExists(Tenant $tenant, string $id): bool
{
    return $tenant->run(fn (): bool => WorkOrderAttachment::query()->whereKey($id)->exists());
}

test('a row never confirmed is deleted after 24 hours, with its object; one younger than that stays; a confirmed one is never deleted by this step', function (): void {
    Queue::fake();
    $old = cleanupRow($this->a, $this->orderA, [], Attachments::jpeg(300), $this->now->subHours(25));
    $young = cleanupRow($this->a, $this->orderA, [], Attachments::jpeg(300), $this->now->subHours(23));
    $confirmed = cleanupRow($this->a, $this->orderA, ['confirmed_at' => $this->now->subHours(30)], Attachments::jpeg(300), $this->now->subHours(30));
    $noObject = cleanupRow($this->a, $this->orderA, [], null, $this->now->subHours(48));

    cleanupRun($this->a);

    expect(cleanupExists($this->a, $old['id']))->toBeFalse()->and(StorageProbe::store()->head($old['key']))->toBeNull()
        // the row without an object goes too (nothing was ever sent)
        ->and(cleanupExists($this->a, $noObject['id']))->toBeFalse()
        ->and(cleanupExists($this->a, $young['id']))->toBeTrue()->and(StorageProbe::store()->head($young['key']))->not->toBeNull()
        ->and(cleanupExists($this->a, $confirmed['id']))->toBeTrue()->and(StorageProbe::store()->head($confirmed['key']))->not->toBeNull();
    // the confirmed one is stuck in the verification for 30 hours: it is verified again, not deleted
    Queue::assertPushed(VerifyAttachment::class, fn (VerifyAttachment $job): bool => $job->attachmentId === $confirmed['id'] && $job->companyId === $this->a->id());
});

test('the clock decides: at 23 hours nothing, at 25 hours the row goes (the same row, the clock moved)', function (): void {
    $row = cleanupRow($this->a, $this->orderA, [], Attachments::jpeg(300), $this->now);

    CarbonImmutable::setTestNow($this->now->addHours(23));
    cleanupRun($this->a);
    expect(cleanupExists($this->a, $row['id']))->toBeTrue();

    CarbonImmutable::setTestNow($this->now->addHours(25));
    cleanupRun($this->a);
    expect(cleanupExists($this->a, $row['id']))->toBeFalse()->and(StorageProbe::store()->head($row['key']))->toBeNull();
});

test('a confirmed attachment that nobody decided is queued for verification again after an hour, once per run, and never before', function (): void {
    Queue::fake();
    $stuck = cleanupRow($this->a, $this->orderA, ['confirmed_at' => $this->now->subMinutes(61)], Attachments::jpeg(300), $this->now->subMinutes(70));
    cleanupRow($this->a, $this->orderA, ['confirmed_at' => $this->now->subMinutes(10)], Attachments::jpeg(300), $this->now->subMinutes(20));
    cleanupRow($this->a, $this->orderA, ['status' => 'available', 'confirmed_at' => $this->now->subDays(3), 'verified_size_bytes' => 300, 'verified_etag' => 'abc'], Attachments::jpeg(300), $this->now->subDays(3));

    cleanupRun($this->a);

    Queue::assertPushed(VerifyAttachment::class, 1);
    Queue::assertPushed(VerifyAttachment::class, fn (VerifyAttachment $job): bool => $job->attachmentId === $stuck['id']);
});

test('a removed attachment whose object is still in the bucket loses it and the row says so; the next run finds nothing to do', function (): void {
    $removed = cleanupRow($this->a, $this->orderA, ['status' => 'available', 'confirmed_at' => $this->now->subDay(), 'verified_size_bytes' => 300, 'verified_etag' => 'x',
        'deleted_at' => $this->now->subMinutes(5), 'deleted_by' => (string) $this->a->owner->getKey()], Attachments::jpeg(300), $this->now->subDay());
    expect(StorageProbe::store()->head($removed['key']))->not->toBeNull();

    cleanupRun($this->a);

    expect(StorageProbe::store()->head($removed['key']))->toBeNull()
        ->and($this->a->run(fn () => WorkOrderAttachment::query()->whereKey($removed['id'])->value('object_removed_at')))->not->toBeNull();
    // idempotent: a second run changes nothing and is not an error
    cleanupRun($this->a);
    expect(cleanupExists($this->a, $removed['id']))->toBeTrue();
});

test('an object that no live row owns is deleted after an hour (no row, a removed row, a rejected row); the object of a pending or available row, and a recent one, stay', function (): void {
    $available = cleanupRow($this->a, $this->orderA, ['status' => 'available', 'confirmed_at' => $this->now->subDay(), 'verified_size_bytes' => 300, 'verified_etag' => 'x'], Attachments::jpeg(300), $this->now->subDay());
    $pending = cleanupRow($this->a, $this->orderA, [], Attachments::jpeg(300), $this->now->subMinutes(30));
    $rejected = cleanupRow($this->a, $this->orderA, ['status' => 'rejected', 'rejection_reason' => 'signature_mismatch', 'confirmed_at' => $this->now->subDay()], Attachments::jpeg(300), $this->now->subDay());
    $removed = cleanupRow($this->a, $this->orderA, ['status' => 'available', 'confirmed_at' => $this->now->subDay(), 'verified_size_bytes' => 300, 'verified_etag' => 'x', 'deleted_at' => $this->now->subDay(),
        'deleted_by' => (string) $this->a->owner->getKey(), 'object_removed_at' => $this->now->subDay()], Attachments::jpeg(300), $this->now->subDay());
    // an object with no row at all (a PUT over a key whose row the cleanup already removed)
    $orphanKey = $this->a->run(fn () => app(StorageKey::class)->attachment($this->orderA, (string) Str::uuid7()));
    StorageProbe::putObject($orphanKey, Attachments::jpeg(300), 'image/jpeg');

    // an hour and a half later every object is older than the grace period; the pending row is 2 hours old, still within its 24
    CarbonImmutable::setTestNow($this->now->addMinutes(90));
    cleanupRun($this->a);

    expect(StorageProbe::store()->head($orphanKey))->toBeNull()->and(StorageProbe::store()->head($rejected['key']))->toBeNull()->and(StorageProbe::store()->head($removed['key']))->toBeNull()
        ->and(StorageProbe::store()->head($available['key']))->not->toBeNull()->and(StorageProbe::store()->head($pending['key']))->not->toBeNull();
});

test('a recent orphan object (a PUT that may belong to a row about to exist) is left for the next run', function (): void {
    $key = $this->a->run(fn () => app(StorageKey::class)->attachment($this->orderA, (string) Str::uuid7()));
    StorageProbe::putObject($key, Attachments::jpeg(300), 'image/jpeg');

    cleanupRun($this->a);

    expect(StorageProbe::store()->head($key))->not->toBeNull();
});

test('US-SEC-01: the job of one company never touches the rows or the objects of another, whatever the age', function (): void {
    $mine = cleanupRow($this->a, $this->orderA, [], Attachments::jpeg(300), $this->now->subDays(3));
    $theirs = cleanupRow($this->b, $this->orderB, [], Attachments::jpeg(300), $this->now->subDays(3));
    $theirsOrphan = $this->b->run(fn () => app(StorageKey::class)->attachment($this->orderB, (string) Str::uuid7()));
    StorageProbe::putObject($theirsOrphan, Attachments::jpeg(300), 'image/jpeg');
    CarbonImmutable::setTestNow($this->now->addHours(3));

    cleanupRun($this->a);

    expect(cleanupExists($this->a, $mine['id']))->toBeFalse()
        ->and(cleanupExists($this->b, $theirs['id']))->toBeTrue()->and(StorageProbe::store()->head($theirs['key']))->not->toBeNull()
        ->and(StorageProbe::store()->head($theirsOrphan))->not->toBeNull();

    cleanupRun($this->b);
    expect(cleanupExists($this->b, $theirs['id']))->toBeFalse()->and(StorageProbe::store()->head($theirs['key']))->toBeNull()->and(StorageProbe::store()->head($theirsOrphan))->toBeNull();
});

test('the command queues one job per company that has something to clean, from the rows (a function that sees ids only) and from the bucket', function (): void {
    Queue::fake();
    cleanupRow($this->a, $this->orderA, [], Attachments::jpeg(300), $this->now->subDays(2));
    // company B has nothing old; a company that exists only in the bucket (its rows are long gone) is found from the bucket
    cleanupRow($this->b, $this->orderB, [], Attachments::jpeg(300), $this->now->subMinutes(5));
    $ghost = (string) Str::uuid7();
    StorageProbe::putObject("companies/$ghost/work-orders/".Str::uuid7().'/attachments/'.Str::uuid7(), Attachments::jpeg(300), 'image/jpeg');

    Artisan::call('attachments:cleanup');

    Queue::assertPushed(CleanupCompanyAttachments::class, fn (CleanupCompanyAttachments $job): bool => $job->companyId === $this->a->id() && $job->queue === 'files');
    Queue::assertPushed(CleanupCompanyAttachments::class, fn (CleanupCompanyAttachments $job): bool => $job->companyId === $ghost);
    // the job carries the id of the company and nothing else
    Queue::assertPushed(CleanupCompanyAttachments::class, fn (CleanupCompanyAttachments $job): bool => array_keys(get_object_vars($job)) !== [] && ! in_array('storageKey', array_keys(get_object_vars($job)), true));
});

test('the cleanup is scheduled hourly, on one server, without overlapping', function (): void {
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'attachments:cleanup'));

    expect($event)->not->toBeNull()->and($event->expression)->toBe('0 * * * *')->and($event->onOneServer)->toBeTrue()->and($event->withoutOverlapping)->toBeTrue();
});
