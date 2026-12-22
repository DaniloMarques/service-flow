<?php

use App\Providers\AppServiceProvider;
use App\Support\Docs\ApiDocsController;
use Illuminate\Support\Facades\Route;

// the local API documentation page. Present only in APP_ENV=local, from files on disk, no external request.

test('the documentation routes exist only in the local environment', function (): void {
    foreach (['local' => true, 'testing' => false, 'staging' => false, 'production' => false, 'Local' => false] as $environment => $expected) {
        expect(AppServiceProvider::devDocsAllowed($environment))->toBe($expected, $environment);
    }

    // This suite runs in the testing environment: nothing is registered
    expect(app()->environment())->toBe('testing')
        ->and(array_filter(Route::getRoutes()->getRoutes(), fn ($route): bool => str_starts_with($route->uri(), 'api/dev')))->toBe([]);

    $this->get('/api/dev/docs')->assertNotFound();
});

test('the page, the contract and the vendored Redoc bundle are served from the project files, with a policy that refuses every external request', function (): void {
    Route::get('api/dev/docs', [ApiDocsController::class, 'page']);
    Route::get('api/dev/docs/openapi.yaml', [ApiDocsController::class, 'spec']);
    Route::get('api/dev/docs/redoc.js', [ApiDocsController::class, 'script']);

    $page = $this->get('/api/dev/docs')->assertOk();
    expect((string) $page->headers->get('Content-Type'))->toStartWith('text/html')
        ->and((string) $page->headers->get('Content-Security-Policy'))->toContain("default-src 'self'")->not->toContain('http')
        ->and($page->getContent())->toContain('/api/dev/docs/openapi.yaml')->toContain('/api/dev/docs/redoc.js')
        ->and($page->getContent())->not->toMatch('#https?://#');

    $spec = $this->get('/api/dev/docs/openapi.yaml')->assertOk();
    expect($spec->baseResponse->getFile()->getContent())->toBe(file_get_contents(base_path('../docs/architecture/api/openapi/openapi.yaml')));

    $script = $this->get('/api/dev/docs/redoc.js')->assertOk();
    $vendored = (string) file_get_contents(base_path('../redoc/VENDORED.txt'));
    preg_match('/sha256:\s+([0-9a-f]{64})\s+redoc\.standalone\.js/', $vendored, $match);

    expect($script->baseResponse->getFile()->getPathname())->toEndWith('redoc/redoc.standalone.js')
        ->and(hash_file('sha256', base_path('../redoc/redoc.standalone.js')))->toBe($match[1])
        ->and($vendored)->toContain('redoc@3.4.1')->toContain('MIT')
        ->and(is_file(base_path('../redoc/LICENSE')))->toBeTrue();
});
