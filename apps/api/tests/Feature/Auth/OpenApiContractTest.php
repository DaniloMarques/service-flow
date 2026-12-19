<?php

use Illuminate\Support\Facades\Route;
use Tests\Support\OpenApiContract;

// The validator that the auth tests rely on, checked against the contract itself: every example of the auth
// operations validates against its own schema, and a response that deviates is caught.

const AUTH_OPERATIONS = [
    ['POST', '/auth/login'], ['POST', '/auth/logout'], ['GET', '/auth/me'], ['PATCH', '/auth/me'], ['PUT', '/auth/me/password'],
    ['POST', '/auth/register-company'], ['POST', '/auth/forgot-password'], ['POST', '/auth/reset-password'],
    ['POST', '/auth/session/keep-alive'], ['GET', '/sanctum/csrf-cookie'],
];

test('the contract file is mounted and has the ten identity operations', function (): void {
    expect(OpenApiContract::available())->toBeTrue(OpenApiContract::path());

    foreach (AUTH_OPERATIONS as [$method, $path]) {
        expect(OpenApiContract::document()['paths'][$path][strtolower($method)] ?? null)->not->toBeNull("$method $path");
    }
});

test('the implemented routes match the contract paths and methods one to one', function (): void {
    $implemented = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->uri(), 'api/v1/auth/') || $route->uri() === 'sanctum/csrf-cookie')
        ->flatMap(fn ($route) => collect($route->methods())->reject(fn ($m) => in_array($m, ['HEAD', 'OPTIONS']))->map(fn ($m) => $m.' '.preg_replace('#^/api/v1#', '', '/'.$route->uri())))
        ->sort()->values()->all();

    $contract = collect(AUTH_OPERATIONS)->map(fn ($op) => $op[0].' '.$op[1])->sort()->values()->all();

    expect($implemented)->toBe($contract);
});

test('every response example of the auth operations validates against its own schema', function (): void {
    $checked = 0;
    foreach (AUTH_OPERATIONS as [$method, $path]) {
        $operation = OpenApiContract::document()['paths'][$path][strtolower($method)];
        foreach ($operation['responses'] as $status => $response) {
            if (isset($response['$ref'])) {
                $name = basename($response['$ref']);
                $response = OpenApiContract::document()['components']['responses'][$name];
            }
            foreach ($response['content'] ?? [] as $media) {
                $examples = isset($media['example']) ? [$media['example']] : array_column($media['examples'] ?? [], 'value');
                foreach ($examples as $example) {
                    OpenApiContract::assertSchema(json_encode($example), $media['schema'], "$method $path $status example");
                    $checked++;
                }
            }
        }
    }

    expect($checked)->toBeGreaterThan(15);
});

test('a response that deviates from the schema is caught', function (): void {
    $broken = ['data' => ['user' => ['id' => 'not-a-uuid', 'name' => 'x'], 'company' => [], 'membership' => [], 'memberships' => [], 'permissions' => [], 'technician_id' => null]];

    expect(fn () => OpenApiContract::assertSchema(json_encode($broken), ['$ref' => '#/components/schemas/MeResponse'], 'broken Me'))
        ->toThrow(RuntimeException::class);
});
