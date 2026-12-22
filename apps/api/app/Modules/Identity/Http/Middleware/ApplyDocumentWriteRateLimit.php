<?php

namespace App\Modules\Identity\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware "limit-document-write": a write of a customer that carries a `document` answers differently when the
 * number belongs to another customer (409 with the id), so it is the same oracle as the search by document and shares its budget
 * (`customer-search`, 10 a minute and 60 an hour per user). A write without a document, or that clears it (`null`), is not counted.
 * The body is read as the request will be validated (JSON only, the query is never read), before the validation, so a number
 * that is invalid counts too.
 */
final class ApplyDocumentWriteRateLimit
{
    public function __construct(private readonly RateLimitGate $gate) {}

    public function handle(Request $request, Closure $next): Response
    {
        $document = $request->json('document');
        $carriesDocument = $document !== null && $document !== '';

        return ($carriesDocument ? $this->gate->enforce($request, ['customer-search']) : null) ?? $next($request);
    }
}
