<?php

namespace Tests\Support;

use Illuminate\Testing\TestResponse;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Checks real responses against docs/architecture/api/openapi/openapi.yaml (the written contract).
 * OpenAPI 3.1 documents are JSON Schema 2020-12, so the whole document is loaded as one schema resource and a
 * response is validated against the schema that the operation names, with `$ref` resolved inside the same document.
 * The compose file mounts docs/ read only at /var/www/docs for this purpose.
 */
final class OpenApiContract
{
    private static ?array $document = null;

    public static function available(): bool
    {
        return is_file(self::path());
    }

    public static function path(): string
    {
        return (string) (getenv('OPENAPI_PATH') ?: base_path('../docs/architecture/api/openapi/openapi.yaml'));
    }

    /**
     * Headers that every response may carry whatever the operation declares: HTTP and framework basics, the request id
     * (conventions.md 3.3), the session instants of every authenticated response, the informative rate limit headers.
     * Anything else must be declared by the operation, or the response is refused: a header that leaks (a debug token,
     * a server banner) or a contract that forgot one is caught here.
     */
    public const CROSS_CUTTING_HEADERS = [
        'cache-control', 'content-type', 'content-length', 'date', 'set-cookie', 'vary',
        'x-request-id', 'x-session-idle-expires-at', 'x-session-absolute-expires-at', 'x-ratelimit-limit', 'x-ratelimit-remaining',
    ];

    /**
     * Every operation of the contract, in the order of the file.
     *
     * @return array<string, array{operationId: string, method: string, path: string, uri: string, security: list<string>, permission: string, operation: array<string, mixed>}>
     */
    public static function operations(): array
    {
        $operations = [];

        foreach (self::document()['paths'] as $path => $item) {
            // A path item with its own `servers` lives outside /api/v1 (GET /sanctum/csrf-cookie).
            $uri = isset($item['servers']) ? ltrim($path, '/') : 'api/v1'.$path;

            foreach (['get', 'post', 'put', 'patch', 'delete'] as $method) {
                if (! isset($item[$method])) {
                    continue;
                }

                $operation = $item[$method];
                $operations[$operation['operationId']] = [
                    'operationId' => $operation['operationId'],
                    'method' => strtoupper($method),
                    'path' => $path,
                    'uri' => $uri,
                    'security' => array_merge(...array_map('array_keys', $operation['security'] ?? self::document()['security'])),
                    'permission' => (string) ($operation['x-required-permission'] ?? ''),
                    'operation' => $operation,
                ];
            }
        }

        return $operations;
    }

    /** @return array<string, mixed> */
    public static function operation(string $operationId): array
    {
        return self::operations()[$operationId] ?? throw new RuntimeException("Operation $operationId is not in the contract.");
    }

    /**
     * Asserts the response of a feature test against the operation it answers (status declared, content type, declared
     * headers present, no undeclared header, body against the schema). The one call every package uses on its responses.
     */
    public static function assertOperation(TestResponse $response, string $operationId, ?int $status = null): void
    {
        $operation = self::operation($operationId);

        self::assertResponse($response, $operation['method'], $operation['path'], $status);
    }

    /**
     * Asserts status, content type, declared headers, undeclared headers and body schema of a response for one operation.
     */
    public static function assertResponse(TestResponse $response, string $method, string $path, ?int $status = null): void
    {
        $status ??= $response->getStatusCode();
        $operation = self::document()['paths'][$path][strtolower($method)] ?? throw new RuntimeException("Operation $method $path is not in the contract.");
        $declared = $operation['responses'][(string) $status] ?? throw new RuntimeException("Status $status is not declared for $method $path.");
        $declared = self::resolveRef($declared);

        if (($response->getStatusCode()) !== $status) {
            throw new RuntimeException("Expected $status but got {$response->getStatusCode()}: ".$response->getContent());
        }

        foreach ($declared['headers'] ?? [] as $header => $definition) {
            // The cookie is set by the cookie jar of the framework, not as a plain header of the test response
            if ($header === 'Set-Cookie') {
                continue;
            }
            // A declared header is expected unless the contract says `required: false` (the replay mark of an idempotent creation)
            if ((self::resolveRef($definition)['required'] ?? true) === false) {
                continue;
            }
            expect($response->headers->has($header))->toBeTrue("Header $header is declared for $method $path $status");
        }

        self::assertNoUndeclaredHeaders($response, array_keys($declared['headers'] ?? []), "$method $path $status");

        $content = $declared['content'] ?? [];
        if ($content === []) {
            expect($response->getContent())->toBe('', "$method $path $status has no body in the contract");

            return;
        }

        // Several types may be declared (the three image types of the logo): the response must be one of them
        $actual = (string) $response->headers->get('Content-Type');
        $type = collect(array_keys($content))->first(fn (string $declaredType): bool => str_starts_with($actual, $declaredType));
        expect($type)->not->toBeNull("Content-Type [$actual] is none of: ".implode(', ', array_keys($content)));

        // A file is delivered by the proxy: there is no body here to validate against a schema
        if (! str_contains((string) $type, 'json')) {
            return;
        }

        self::assertSchema((string) $response->getContent(), $content[$type]['schema'], "$method $path $status");
    }

    /**
     * @param  list<string>  $declaredHeaders  names declared by the response
     */
    public static function assertNoUndeclaredHeaders(TestResponse $response, array $declaredHeaders, string $label): void
    {
        $allowed = array_map('strtolower', [...$declaredHeaders, ...self::CROSS_CUTTING_HEADERS]);
        $undeclared = array_values(array_diff(array_map('strtolower', $response->headers->keys()), $allowed));

        if ($undeclared !== []) {
            throw new RuntimeException("Response of $label carries headers the contract does not declare: ".implode(', ', $undeclared));
        }
    }

    /** Validates a JSON string against a schema node of the document (inline or `$ref`). */
    public static function assertSchema(string $json, array $schema, string $label): void
    {
        $document = self::document();
        $root = json_decode(json_encode($document), false);
        $validator = new Validator;
        $validator->resolver()->registerRaw($root, 'urn:serviceflow:openapi');
        // Every `$ref` of the node (also the ones inside anyOf, oneOf and allOf) points into the registered document
        $schemaObject = json_decode(str_replace('"$ref":"#/', '"$ref":"urn:serviceflow:openapi#/', (string) json_encode($schema, JSON_UNESCAPED_SLASHES)));

        $result = $validator->validate(json_decode($json), $schemaObject);

        if (! $result->isValid()) {
            $errors = (new ErrorFormatter)->format($result->error());
            throw new RuntimeException("Response of $label does not match the contract: ".json_encode($errors, JSON_UNESCAPED_UNICODE));
        }
    }

    /** @return array<string, mixed> */
    public static function document(): array
    {
        return self::$document ??= Yaml::parseFile(self::path());
    }

    /** @param  array<string, mixed>  $node */
    private static function resolveRef(array $node): array
    {
        while (isset($node['$ref'])) {
            $pointer = array_filter(explode('/', ltrim((string) $node['$ref'], '#')), fn (string $part): bool => $part !== '');
            $target = self::document();
            foreach ($pointer as $part) {
                $target = $target[$part];
            }
            $node = $target;
        }

        return $node;
    }
}
