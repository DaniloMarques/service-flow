<?php

use App\Modules\Files\Attachments\AttachmentRecord;
use App\Modules\Files\Delivery\AttachmentDelivery;
use App\Support\Http\ProblemException;
use Illuminate\Support\Str;
use Tests\Support\Cleanup;
use Tests\Support\Files\StorageProbe;
use Tests\Support\Tenant;
use Tests\Support\Tenants;

// The class of the delivery: what it answers for an attachment the caller has authorized, and what it refuses
// on its own. The HTTP proof through Nginx is in tests/Stack/DeliveryStackTest.php (make verify-delivery).

beforeEach(function (): void {
    Cleanup::all();
});

afterEach(function (): void {
    StorageProbe::cleanup();
    Cleanup::all();
});

function record(Tenant $tenant, array $override = []): AttachmentRecord
{
    $args = [
        'id' => (string) Str::uuid7(),
        'companyId' => $tenant->id(),
        'storageKey' => 'companies/'.$tenant->id().'/work-orders/'.Str::uuid7().'/attachments/'.Str::uuid7(),
        'contentType' => 'application/pdf',
        'declaredSizeBytes' => 100,
        'status' => 'available',
        'removed' => false,
        'originalFilename' => 'laudo final.pdf',
    ];

    return new AttachmentRecord(...array_merge($args, $override));
}

test('200 with an X-Accel-Redirect to the internal location, a presigned GET of 30 s for the internal host', function (): void {
    $tenant = Tenants::create();
    $attachment = record($tenant);

    $response = $tenant->run(fn () => app(AttachmentDelivery::class)->response($attachment));
    $redirect = $response->headers->get('X-Accel-Redirect');
    parse_str((string) parse_url($redirect, PHP_URL_QUERY), $query);

    expect($response->getStatusCode())->toBe(200)->and($response->getContent())->toBe('')
        ->and($redirect)->toStartWith('/_storage/'.StorageProbe::bucket().'/'.$attachment->storageKey.'?')
        ->and($query['X-Amz-SignedHeaders'])->toBe('host')
        ->and((int) $query['X-Amz-Expires'])->toBe(30)
        ->and($query)->toHaveKey('X-Amz-Signature');
});

test('the redirect really works against the engine: the presigned GET of the internal host is accepted', function (): void {
    $tenant = Tenants::create();
    $attachment = record($tenant);
    StorageProbe::putObject($attachment->storageKey, '%PDF-1.7 the file', 'application/pdf');

    $redirect = $tenant->run(fn () => app(AttachmentDelivery::class)->response($attachment))->headers->get('X-Accel-Redirect');
    $internalPath = substr((string) $redirect, strlen('/_storage'));

    // What nginx does: the internal Host that was signed, and nothing else of the client
    $ok = StorageProbe::raw('GET', $internalPath);
    expect($ok->getStatusCode())->toBe(200)->and((string) $ok->getBody())->toBe('%PDF-1.7 the file');

    $tampered = StorageProbe::raw('GET', str_replace($attachment->storageKey, 'companies/other/'.basename($attachment->storageKey), $internalPath));
    expect($tampered->getStatusCode())->toBe(403);
});

test('Content-Type is the one of the database, non-images are attachments, images need no disposition', function (): void {
    $tenant = Tenants::create();
    $delivery = fn (array $override) => $tenant->run(fn () => app(AttachmentDelivery::class)->response(record($tenant, $override)));

    $pdf = $delivery(['contentType' => 'application/pdf']);
    expect($pdf->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($pdf->headers->get('Content-Disposition'))->toBe('attachment; filename="laudo final.pdf"')
        ->and($pdf->headers->get('Cache-Control'))->toContain('no-store');

    foreach (['image/jpeg', 'image/png', 'image/webp'] as $image) {
        $response = $delivery(['contentType' => $image]);
        expect($response->headers->get('Content-Type'))->toBe($image)
            ->and($response->headers->has('Content-Disposition'))->toBeFalse();
    }

    // a type recorded with parameters is reduced to the bare type
    expect($delivery(['contentType' => 'Application/PDF; charset=utf-8'])->headers->get('Content-Type'))->toBe('application/pdf');
});

test('the file name of the disposition cannot break the header', function (): void {
    $tenant = Tenants::create();
    $disposition = fn (?string $name) => $tenant->run(fn () => app(AttachmentDelivery::class)->response(record($tenant, ['originalFilename' => $name])))->headers->get('Content-Disposition');

    expect($disposition(null))->toBe('attachment')
        ->and($disposition(''))->toBe('attachment')
        // control characters and quotes become underscores: the value stays one quoted token, on one line
        ->and($disposition("a\r\nSet-Cookie: x=1.pdf"))->toBe('attachment; filename="a_Set-Cookie: x=1.pdf"')
        ->and($disposition('"; filename=evil.html; x="'))->toBe('attachment; filename="_; filename=evil.html; x=_"')
        ->and($disposition('relatório 100%.pdf'))->toBe('attachment; filename="relat_rio 100_.pdf"; filename*=utf-8\'\'relat%C3%B3rio%20100%25.pdf')
        ->and($disposition('../../etc/passwd'))->not->toContain('/');
});

test('pending, rejected, removed, another company, a foreign prefix or a type outside the four are all not found', function (string $case, array $override): void {
    $tenant = Tenants::create();
    $other = Tenants::create('Empresa B');
    $override = array_map(fn ($value) => $value === '@other-company' ? $other->id() : $value, $override);
    if (($override['storageKey'] ?? null) === '@other-prefix') {
        $override['storageKey'] = 'companies/'.$other->id().'/work-orders/x/attachments/y';
    }

    $attempt = fn () => $tenant->run(fn () => app(AttachmentDelivery::class)->response(record($tenant, $override)));

    expect($attempt)->toThrow(ProblemException::class);
    try {
        $attempt();
    } catch (ProblemException $e) {
        expect($e->problemCode)->toBe('not_found', $case);
    }
})->with([
    'pending' => ['pending', ['status' => 'pending']],
    'rejected' => ['rejected', ['status' => 'rejected']],
    'removed (soft deleted)' => ['removed', ['removed' => true]],
    'row of another company' => ['company', ['companyId' => '@other-company']],
    'key under the prefix of another company (ISO-58)' => ['prefix', ['storageKey' => '@other-prefix']],
    'key that only looks like the prefix' => ['lookalike', ['storageKey' => 'companies-x/anything']],
    'recorded type text/html' => ['html', ['contentType' => 'text/html']],
    'recorded type svg' => ['svg', ['contentType' => 'image/svg+xml']],
]);
