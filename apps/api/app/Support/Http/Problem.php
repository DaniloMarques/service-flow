<?php

namespace App\Support\Http;

use App\Http\Middleware\AssignRequestId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * RFC 9457 Problem Details with the ServiceFlow extensions (api/conventions.md 3.2): `code` and `request_id`
 * always, `errors` on a 422, `retry_after_seconds` on a 429. The body never carries stack traces or secrets.
 */
final class Problem
{
    /**
     * Problem of the catalog: status, title and detail come from the code and the language of the request.
     *
     * @param  array<string, mixed>  $extensions  extra members (errors, retry_after_seconds)
     * @param  array<string, string>  $headers
     */
    public static function for(Request $request, string $code, array $extensions = [], array $headers = [], ?string $detail = null): JsonResponse
    {
        $status = ProblemCatalog::status($code);
        [$title, $text] = ProblemCatalog::texts($code, self::locale($request));

        return self::response($request, $status, $code, $title, $detail ?? $text, $extensions, $headers);
    }

    /**
     * @param  array<string, mixed>  $extensions
     * @param  array<string, string>  $headers
     */
    public static function response(Request $request, int $status, string $code, string $title, string $detail, array $extensions = [], array $headers = []): JsonResponse
    {
        $requestId = $request->attributes->get('request_id');
        // `errors` is a map of the field name to its errors, always an object: a list of one entry under the key 0 is still a map
        if (isset($extensions['errors']) && is_array($extensions['errors'])) {
            $extensions['errors'] = (object) $extensions['errors'];
        }

        return response()->json([
            'type' => 'urn:serviceflow:problem:'.$code,
            'title' => $title,
            'status' => $status,
            'detail' => $detail,
            'instance' => '/'.$request->path(),
            'code' => $code,
            'request_id' => $requestId,
            ...$extensions,
        ], $status, [
            'Content-Type' => 'application/problem+json',
            AssignRequestId::HEADER => $requestId,
            ...$headers,
        ]);
    }

    /** `pt-BR` (default, the product language) or `en`, from Accept-Language. */
    public static function locale(Request $request): string
    {
        return $request->getPreferredLanguage(['pt-BR', 'en']) === 'en' ? 'en' : 'pt-BR';
    }
}
