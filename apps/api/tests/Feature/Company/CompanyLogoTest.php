<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Tenancy\Models\Company;
use GuzzleHttp\Client;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Tests\Support\Browser;
use Tests\Support\Files\StorageProbe;
use Tests\Support\OpenApiContract;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-TEN-04 (the logo), US-SEC-04 (storage by company, authorized delivery) and BR-SEC-03: the whole path against the real
// storage engine of the Compose stack: presigned PUT, verification of the object, delivery by X-Accel-Redirect.

uses(DatabaseTransactions::class);

const PNG_HEAD = "\x89PNG\r\n\x1a\n";

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $this->owner = SignedIn::as($this, $this->a, 'owner');
});

afterEach(fn () => StorageProbe::cleanup());

function png(int $size = 2048): string
{
    return PNG_HEAD.str_repeat('p', $size - strlen(PNG_HEAD));
}

/** Asks for the upload URL and returns the answer (the key of the object is tracked for the cleanup). */
function logoUpload(Browser $browser, string $type = 'image/png', int $size = 2048): TestResponse
{
    $response = $browser->post('/api/v1/companies/current/logo/upload-url', ['content_type' => $type, 'size_bytes' => $size]);
    if ($response->getStatusCode() === 201 && preg_match('#/serviceflow-test/(companies/[^?]+)#', (string) $response->json('data.url'), $m) === 1) {
        StorageProbe::track($m[1]);
    }

    return $response;
}

function keyOf(TestResponse $upload): string
{
    preg_match('#/serviceflow-test/(companies/[^?]+)#', (string) $upload->json('data.url'), $m);

    return $m[1];
}

test('the whole path: upload URL, PUT to the storage, confirmation, authorized read, removal', function (): void {
    $upload = logoUpload($this->owner);

    $upload->assertCreated()->assertJsonPath('data.method', 'PUT')->assertJsonPath('data.headers.Content-Type', 'image/png')->assertJsonPath('data.headers.Content-Length', '2048')
        ->assertJsonPath('data.max_size_bytes', 10 * 1024 * 1024);
    OpenApiContract::assertOperation($upload, 'createCompanyLogoUploadUrl');
    $key = keyOf($upload);
    // The key is built by the server from ids: company, "branding" and a new uuid
    expect($key)->toMatch('#^companies/'.$this->a->id().'/branding/[0-9a-f-]{36}$#')->and($upload->json('data.url'))->toContain('localhost:8334');

    expect(StorageProbe::put($upload->json('data.url'), png(), 'image/png'))->toBe(['status' => 200, 'code' => '']);

    $confirmed = $this->owner->post('/api/v1/companies/current/logo/confirm', ['upload_id' => $upload->json('data.upload_id')]);
    $confirmed->assertOk()->assertJsonPath('data.has_logo', true);
    OpenApiContract::assertOperation($confirmed, 'confirmCompanyLogoUpload');
    expect(json_encode($confirmed->json()))->not->toContain($key);
    $this->a->run(function () use ($key): void {
        $company = Company::query()->first();
        expect($company->logo_storage_key)->toBe($key)->and($company->logo_content_type)->toBe('image/png');
        expect(AuditLog::query()->where('event_type', 'company.settings_updated')->sole()->changes['logo'])->toEqual(['old' => false, 'new' => true]);
    });

    // Any member of the company reads it, through the proxy: the API only authorizes and points
    foreach (['owner', 'dispatcher', 'technician'] as $role) {
        $read = SignedIn::as($this, $this->a, $role)->get('/api/v1/companies/current/logo');
        $read->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Content-Type', 'image/png');
        expect($read->headers->get('X-Accel-Redirect'))->toStartWith('/_storage/')->toContain($key)
            ->and($read->headers->get('Cache-Control'))->toContain('no-store')->and($read->getContent())->toBe('');
    }
    OpenApiContract::assertOperation($this->owner->get('/api/v1/companies/current/logo'), 'getCompanyLogo');

    $removed = $this->owner->call('DELETE', '/api/v1/companies/current/logo');
    $removed->assertNoContent();
    OpenApiContract::assertOperation($removed, 'deleteCompanyLogo');
    expect(StorageProbe::store()->head($key))->toBeNull()
        ->and($this->owner->get('/api/v1/companies/current')->json('data.has_logo'))->toBeFalse();
    $this->owner->get('/api/v1/companies/current/logo')->assertNotFound();
    OpenApiContract::assertOperation($this->owner->get('/api/v1/companies/current/logo'), 'getCompanyLogo', 404);
    $this->owner->call('DELETE', '/api/v1/companies/current/logo')->assertNotFound();
});

test('a new logo replaces the old one and deletes its object', function (): void {
    $first = logoUpload($this->owner);
    StorageProbe::put($first->json('data.url'), png(), 'image/png');
    $this->owner->post('/api/v1/companies/current/logo/confirm', ['upload_id' => $first->json('data.upload_id')])->assertOk();

    $second = logoUpload($this->owner, 'image/png', 4096);
    StorageProbe::put($second->json('data.url'), png(4096), 'image/png');
    $this->owner->post('/api/v1/companies/current/logo/confirm', ['upload_id' => $second->json('data.upload_id')])->assertOk();

    expect(StorageProbe::store()->head(keyOf($first)))->toBeNull()->and(StorageProbe::store()->head(keyOf($second)))->not->toBeNull()
        ->and($this->a->run(fn () => Company::query()->first()->logo_storage_key))->toBe(keyOf($second));
});

test('the upload URL: only JPEG, PNG and WebP up to 10 MB (SVG and anything else are refused), and nothing but those two fields', function (): void {
    foreach (['image/svg+xml', 'application/pdf', 'text/html', 'image/gif'] as $type) {
        logoUpload($this->owner, $type)->assertStatus(422)->assertJsonPath('errors.content_type.0.code', 'invalid_choice');
    }
    foreach (['image/jpeg', 'image/webp'] as $type) {
        logoUpload($this->owner, $type)->assertCreated();
    }
    $tooBig = logoUpload($this->owner, 'image/png', 10 * 1024 * 1024 + 1);
    $tooBig->assertStatus(422)->assertJsonPath('errors.size_bytes.0.code', 'out_of_range');
    OpenApiContract::assertOperation($tooBig, 'createCompanyLogoUploadUrl', 422);
    logoUpload($this->owner, 'image/png', 0)->assertStatus(422);
    $this->owner->post('/api/v1/companies/current/logo/upload-url', ['content_type' => 'image/png', 'size_bytes' => 10, 'key' => 'companies/x'])->assertStatus(422)->assertJsonPath('errors.key.0.code', 'field_not_allowed');
});

test('the confirmation checks the object, not the promise: a file that is not what it says is deleted and refused (422 upload_invalid)', function (): void {
    $upload = logoUpload($this->owner);
    $key = keyOf($upload);
    // A JPEG sent as the PNG that was announced (put straight into the bucket: the check must not depend on the presigned PUT being strict)
    StorageProbe::putObject($key, "\xFF\xD8\xFF\xE0".str_repeat('j', 2044), 'image/png');

    $refused = $this->owner->post('/api/v1/companies/current/logo/confirm', ['upload_id' => $upload->json('data.upload_id')]);

    $refused->assertStatus(422)->assertJsonPath('errors.upload_id.0.code', 'upload_invalid');
    OpenApiContract::assertOperation($refused, 'confirmCompanyLogoUpload', 422);
    expect(StorageProbe::store()->head($key))->toBeNull()->and($this->a->run(fn () => Company::query()->first()->logo_storage_key))->toBeNull();

    // the wrong size, and an object that was never uploaded
    $other = logoUpload($this->owner, 'image/png', 3000);
    StorageProbe::putObject(keyOf($other), png(2999), 'image/png');
    $this->owner->post('/api/v1/companies/current/logo/confirm', ['upload_id' => $other->json('data.upload_id')])->assertStatus(422);
    expect(StorageProbe::store()->head(keyOf($other)))->toBeNull();
    $never = logoUpload($this->owner);
    $this->owner->post('/api/v1/companies/current/logo/confirm', ['upload_id' => $never->json('data.upload_id')])->assertStatus(422)->assertJsonPath('errors.upload_id.0.code', 'upload_invalid');
});

test('an upload id that was altered, invented, or issued to another company is refused, and the object of the other company is not touched', function (): void {
    $theirs = logoUpload(SignedIn::as($this, $this->b, 'owner'));
    StorageProbe::put($theirs->json('data.url'), png(), 'image/png');
    $mine = logoUpload($this->owner);
    StorageProbe::put($mine->json('data.url'), png(), 'image/png');

    foreach ([$theirs->json('data.upload_id'), $mine->json('data.upload_id').'x', 'x'.$mine->json('data.upload_id'), str_repeat('a', 40), 'eyJjIjoieCJ9.'.str_repeat('0', 32)] as $uploadId) {
        $this->owner->post('/api/v1/companies/current/logo/confirm', ['upload_id' => $uploadId])->assertStatus(422)->assertJsonPath('errors.upload_id.0.code', 'upload_invalid');
    }

    expect(StorageProbe::store()->head(keyOf($theirs)))->not->toBeNull()->and($this->a->run(fn () => Company::query()->first()->has_logo ?? null))->toBeNull();
    $this->owner->post('/api/v1/companies/current/logo/confirm', ['upload_id' => $mine->json('data.upload_id')])->assertOk();
});

test('the logo of B is never served to A: a company without a logo answers 404, and a tampered key outside its prefix is not delivered', function (): void {
    $upload = logoUpload(SignedIn::as($this, $this->b, 'owner'));
    StorageProbe::put($upload->json('data.url'), png(), 'image/png');
    SignedIn::as($this, $this->b, 'owner')->post('/api/v1/companies/current/logo/confirm', ['upload_id' => $upload->json('data.upload_id')])->assertOk();

    $this->owner->get('/api/v1/companies/current/logo')->assertNotFound();

    // a corrupted row of A that points at the object of B
    $this->a->run(fn () => Company::query()->update(['logo_storage_key' => keyOf($upload), 'logo_content_type' => 'image/png']));
    $this->owner->get('/api/v1/companies/current/logo')->assertNotFound();
});

test('only company.settings changes the logo (403 for dispatcher and technician, 401 without a session)', function (): void {
    foreach (['dispatcher', 'technician'] as $role) {
        $browser = SignedIn::as($this, $this->a, $role);
        foreach ([['POST', '/api/v1/companies/current/logo/upload-url', ['content_type' => 'image/png', 'size_bytes' => 10]], ['POST', '/api/v1/companies/current/logo/confirm', ['upload_id' => str_repeat('a', 30)]], ['DELETE', '/api/v1/companies/current/logo', []]] as [$method, $uri, $body]) {
            $browser->call($method, $uri, $body)->assertForbidden();
        }
    }
    $anonymous = new Browser($this);
    $anonymous->csrf();
    $anonymous->post('/api/v1/companies/current/logo/upload-url', ['content_type' => 'image/png', 'size_bytes' => 10])->assertUnauthorized();
    OpenApiContract::assertOperation(SignedIn::as($this, $this->a, 'dispatcher')->post('/api/v1/companies/current/logo/upload-url', ['content_type' => 'image/png', 'size_bytes' => 10]), 'createCompanyLogoUploadUrl', 403);
});

test('BR-SEC-02: 30 upload URLs per minute per user (here 2)', function (): void {
    config(['serviceflow.rate_limits.upload_url_per_user_per_minute' => 2]);

    logoUpload($this->owner)->assertCreated();
    logoUpload($this->owner)->assertCreated();
    $limited = logoUpload($this->owner);

    $limited->assertStatus(429);
    OpenApiContract::assertOperation($limited, 'createCompanyLogoUploadUrl', 429);
});

test('an object written again through the same presigned URL after the confirmation is not delivered (404), and the mismatch is logged without the key', function (): void {
    $stream = tempnam(sys_get_temp_dir(), 'sf-logo-log-');
    config(['logging.default' => 'json', 'logging.channels.json.handler_with.stream' => $stream]);
    $upload = logoUpload($this->owner);
    $key = keyOf($upload);
    StorageProbe::put($upload->json('data.url'), png(), 'image/png');
    $this->owner->post('/api/v1/companies/current/logo/confirm', ['upload_id' => $upload->json('data.upload_id')])->assertOk();
    $etag = $this->a->run(fn () => Company::query()->first()->logo_etag);
    expect($etag)->toMatch('/^[0-9a-f]{32}$/');
    $this->owner->get('/api/v1/companies/current/logo')->assertOk();

    // the same URL is still valid for its 10 minutes: HTML of the same size goes over the verified PNG
    $html = '<html><script>alert(1)</script>'.str_repeat('h', 2048 - 31);
    expect(StorageProbe::put($upload->json('data.url'), $html, 'image/png'))->toBe(['status' => 200, 'code' => '']);

    $read = $this->owner->get('/api/v1/companies/current/logo');
    $read->assertNotFound();
    OpenApiContract::assertOperation($read, 'getCompanyLogo', 404);
    expect($read->headers->get('X-Accel-Redirect'))->toBeNull();
    $log = (string) file_get_contents($stream);
    @unlink($stream);
    expect($log)->toContain('files.object.not_intact')->toContain('etag_changed')->toContain($this->a->id())->not->toContain($key)->not->toContain('alert(1)');
    // the verified ETag of the row did not move, and a new, verified logo is delivered again
    expect($this->a->run(fn () => Company::query()->first()->logo_etag))->toBe($etag);
    $second = logoUpload($this->owner);
    StorageProbe::put($second->json('data.url'), png(), 'image/png');
    $this->owner->post('/api/v1/companies/current/logo/confirm', ['upload_id' => $second->json('data.upload_id')])->assertOk();
    $this->owner->get('/api/v1/companies/current/logo')->assertOk();
});

test('with two different objects written over the key while it is confirmed, the ETag that is kept is always the one of the PNG that was checked', function (): void {
    config(['serviceflow.rate_limits.api_authenticated_per_user_per_minute' => 100000, 'serviceflow.rate_limits.upload_url_per_user_per_minute' => 100000]);
    $upload = logoUpload($this->owner);
    $key = keyOf($upload);
    $png = png();
    $html = '<html><script>alert(1)</script>'.str_repeat('h', 2048 - 31);
    StorageProbe::putObject($key, $png, 'image/png');

    $process = proc_open(
        [PHP_BINARY, __DIR__.'/../../Support/alternate-puts-worker.php', json_encode(['key' => $key, 'a' => base64_encode($png), 'b' => base64_encode($html), 'until' => microtime(true) + 4.5])],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        array_merge(getenv(), ['APP_ENV' => 'testing']),
    );

    $confirmed = 0;
    $refused = 0;
    $deadline = microtime(true) + 3.0;
    while (microtime(true) < $deadline) {
        $response = $this->owner->post('/api/v1/companies/current/logo/confirm', ['upload_id' => $upload->json('data.upload_id')]);
        if ($response->getStatusCode() === 200) {
            $confirmed++;
            // the ETag of the HTML (the object that the check must never seal) is not what the row keeps
            expect($this->a->run(fn () => Company::query()->first()->logo_etag))->toBe(md5($png), 'the ETag kept is the one of the PNG');
        } else {
            $refused++;
            $response->assertStatus(422);
        }
    }
    $writes = (int) (json_decode((string) stream_get_contents($pipes[1]), true)['writes'] ?? 0);
    proc_close($process);
    // The thousands of overwrites leave garbage that the storage engine only collects later, and until it does it may refuse new writes:
    // ask it to compact now (the master of the engine, on the Compose network; a failure here is not a failure of the test)
    try {
        (new Client(['http_errors' => false, 'timeout' => 20]))->get('http://storage:9333/vol/vacuum?garbageThreshold=0.0001');
    } catch (Throwable) {
    }

    expect($confirmed + $refused)->toBeGreaterThan(10)->and($confirmed)->toBeGreaterThan(0)->and($writes)->toBeGreaterThan(50);
});
