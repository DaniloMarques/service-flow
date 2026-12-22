<?php

use Illuminate\Http\Response;
use Illuminate\Testing\TestResponse;
use Tests\Support\OpenApiContract;

// The validator that the feature tests rely on, checked against the contract itself: every example of the auth
// operations validates against its own schema, and a response that deviates is caught. The route to contract match
// (method, path, operationId, security) of every operation is in tests/Feature/Contract/RouteConformanceTest.php.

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

test('a response that carries a header the contract does not declare is caught (a debug header, a server banner)', function (): void {
    $clean = TestResponse::fromBaseResponse(new Response('', 204, ['X-Request-Id' => 'abc', 'Cache-Control' => 'no-store, private']));
    OpenApiContract::assertResponse($clean, 'GET', '/sanctum/csrf-cookie', 204);

    foreach (['X-Debug-Token' => 'a1b2', 'X-Powered-By' => 'PHP/8.5', 'Server' => 'nginx'] as $name => $value) {
        $leaky = TestResponse::fromBaseResponse(new Response('', 204, ['X-Request-Id' => 'abc', $name => $value]));

        expect(fn () => OpenApiContract::assertResponse($leaky, 'GET', '/sanctum/csrf-cookie', 204))
            ->toThrow(RuntimeException::class, strtolower($name));
    }
});

test('assertOperation validates a real response by operationId: status, headers, body', function (): void {
    $response = $this->get('/sanctum/csrf-cookie');

    OpenApiContract::assertOperation($response, 'getCsrfCookie');

    $unauthenticated = $this->getJson('/api/v1/auth/me');
    OpenApiContract::assertOperation($unauthenticated, 'getMe');

    expect(fn () => OpenApiContract::assertOperation($unauthenticated, 'getMe', 200))->toThrow(RuntimeException::class)
        ->and(fn () => OpenApiContract::assertOperation($response, 'doesNotExist'))->toThrow(RuntimeException::class, 'not in the contract');
});
