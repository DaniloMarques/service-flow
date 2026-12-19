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
     * Asserts status, content type, declared headers and body schema of a response for one operation.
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

        foreach (array_keys($declared['headers'] ?? []) as $header) {
            if (in_array($header, ['Set-Cookie', 'Retry-After'], true) && $header === 'Set-Cookie') {
                continue;
            }
            expect($response->headers->has($header))->toBeTrue("Header $header is declared for $method $path $status");
        }

        $content = $declared['content'] ?? [];
        if ($content === []) {
            expect($response->getContent())->toBe('', "$method $path $status has no body in the contract");

            return;
        }

        $type = (string) array_key_first($content);
        expect((string) $response->headers->get('Content-Type'))->toStartWith($type);

        self::assertSchema((string) $response->getContent(), $content[$type]['schema'], "$method $path $status");
    }

    /** Validates a JSON string against a schema node of the document (inline or `$ref`). */
    public static function assertSchema(string $json, array $schema, string $label): void
    {
        $document = self::document();
        $root = json_decode(json_encode($document), false);
        $validator = new Validator;
        $validator->resolver()->registerRaw($root, 'urn:serviceflow:openapi');
        $schemaObject = json_decode(json_encode($schema));
        if (isset($schemaObject->{'$ref'})) {
            $schemaObject->{'$ref'} = 'urn:serviceflow:openapi'.$schemaObject->{'$ref'};
        }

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
