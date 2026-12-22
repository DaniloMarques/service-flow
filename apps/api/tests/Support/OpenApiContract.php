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

    private static ?array $closed = null;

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
        $operation = self::closedDocument()['paths'][$path][strtolower($method)] ?? throw new RuntimeException("Operation $method $path is not in the contract.");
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
        $root = json_decode(json_encode(self::closedDocument()), false);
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

    /**
     * The document as the responses are checked: an object schema that lists `properties` and says nothing about the others is
     * CLOSED, so a field the contract does not declare is a failure (before, only the 48 schemas that wrote
     * `additionalProperties: false` were, and a `company_id` slipped into a response unseen). A schema that says
     * `additionalProperties` (true, or a map of values) or `unevaluatedProperties` keeps what it says. A schema that composes
     * others with `allOf` is closed with `unevaluatedProperties`, which sees through the composition; a schema that is a member of
     * a composition stays open on its own, because it only knows part of the object.
     *
     * @return array<string, mixed>
     */
    public static function closedDocument(): array
    {
        return self::$closed ??= self::buildClosedDocument();
    }

    /** @return array<string, mixed> */
    private static function buildClosedDocument(): array
    {
        $document = self::document();
        $members = self::compositionMembers($document);

        foreach ($document['components']['schemas'] ?? [] as $name => $schema) {
            $document['components']['schemas'][$name] = self::closeSchema($schema, in_array($name, $members, true));
        }
        $document['components']['responses'] = array_map(fn (array $response): array => self::closeResponse($response), $document['components']['responses'] ?? []);
        foreach ($document['paths'] ?? [] as $path => $item) {
            foreach (['get', 'post', 'put', 'patch', 'delete'] as $method) {
                foreach ($item[$method]['responses'] ?? [] as $status => $response) {
                    $document['paths'][$path][$method]['responses'][$status] = self::closeResponse($response);
                }
            }
        }

        return $document;
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    private static function closeResponse(array $response): array
    {
        foreach ($response['content'] ?? [] as $type => $media) {
            if (isset($media['schema']) && is_array($media['schema'])) {
                $response['content'][$type]['schema'] = self::closeSchema($media['schema'], false);
            }
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $document
     * @return list<string> the names of the component schemas that an allOf, anyOf, oneOf or the `then` of a condition uses
     */
    private static function compositionMembers(array $document): array
    {
        $names = [];
        $visit = function (mixed $node) use (&$visit, &$names): void {
            if (! is_array($node)) {
                return;
            }
            $refs = [];
            foreach (['allOf', 'anyOf', 'oneOf'] as $keyword) {
                foreach ((array) ($node[$keyword] ?? []) as $member) {
                    $refs[] = $member['$ref'] ?? null;
                    $refs[] = $member['then']['$ref'] ?? null;
                }
            }
            foreach ($refs as $ref) {
                if (is_string($ref) && str_starts_with($ref, '#/components/schemas/')) {
                    $names[] = substr($ref, strlen('#/components/schemas/'));
                }
            }
            foreach ($node as $key => $child) {
                if (! in_array($key, ['example', 'examples'], true)) {
                    $visit($child);
                }
            }
        };
        $visit($document);

        return array_values(array_unique($names));
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private static function closeSchema(array $schema, bool $isMember): array
    {
        foreach (['properties', 'patternProperties'] as $map) {
            foreach ($schema[$map] ?? [] as $name => $child) {
                $schema[$map][$name] = is_array($child) ? self::closeSchema($child, false) : $child;
            }
        }
        foreach (['items', 'additionalProperties', 'unevaluatedProperties'] as $keyword) {
            if (isset($schema[$keyword]) && is_array($schema[$keyword])) {
                $schema[$keyword] = self::closeSchema($schema[$keyword], false);
            }
        }
        // A condition and its branches describe a part of the object, like the members of a composition: they are never closed on their own
        foreach (['not', 'contains', 'if', 'then', 'else'] as $keyword) {
            if (isset($schema[$keyword]) && is_array($schema[$keyword])) {
                $schema[$keyword] = self::closeSchema($schema[$keyword], true);
            }
        }
        foreach (['allOf', 'anyOf', 'oneOf'] as $keyword) {
            foreach ($schema[$keyword] ?? [] as $index => $member) {
                $schema[$keyword][$index] = is_array($member) ? self::closeSchema($member, true) : $member;
            }
        }

        $says = array_key_exists('additionalProperties', $schema) || array_key_exists('unevaluatedProperties', $schema);
        if ($isMember || $says || isset($schema['anyOf']) || isset($schema['oneOf'])) {
            return $schema;
        }
        if (isset($schema['allOf'])) {
            $schema['unevaluatedProperties'] = false;
        } elseif (isset($schema['properties']) && ($schema['type'] ?? 'object') === 'object') {
            $schema['additionalProperties'] = false;
        }

        return $schema;
    }

    /** @param  array<string, mixed>  $node */
    private static function resolveRef(array $node): array
    {
        while (isset($node['$ref'])) {
            $pointer = array_filter(explode('/', ltrim((string) $node['$ref'], '#')), fn (string $part): bool => $part !== '');
            $target = self::closedDocument();
            foreach ($pointer as $part) {
                $target = $target[$part];
            }
            $node = $target;
        }

        return $node;
    }
}
