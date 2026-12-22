<?php

namespace App\Support\Docs;

use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Local API documentation: the contract rendered by Redoc, from files on disk, with no CDN and no external request.
 * Registered only when APP_ENV is `local` (AppServiceProvider::devDocsAllowed), outside /api/v1, and it serves nothing but
 * three fixed files: the page, the vendored Redoc bundle (infra/redoc) and docs/architecture/api/openapi/openapi.yaml.
 */
class ApiDocsController
{
    public function page(): Response
    {
        $html = <<<'HTML'
            <!doctype html>
            <html lang="en">
            <head>
                <meta charset="utf-8">
                <meta name="viewport" content="width=device-width, initial-scale=1">
                <title>ServiceFlow API (local)</title>
                <style>body { margin: 0; }</style>
            </head>
            <body>
                <redoc spec-url="/api/dev/docs/openapi.yaml"></redoc>
                <script type="module" src="/api/dev/docs/redoc.js"></script>
            </body>
            </html>
            HTML;

        // Nothing leaves the origin: no CDN, no font or image from the web. Redoc asks for its badge on a CDN; the policy refuses it.
        $policy = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; worker-src blob:";

        return new Response($html, 200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store', 'Content-Security-Policy' => $policy]);
    }

    public function spec(): BinaryFileResponse
    {
        return $this->file(base_path('../docs/architecture/api/openapi/openapi.yaml'), 'application/yaml');
    }

    public function script(): BinaryFileResponse
    {
        return $this->file(base_path('../redoc/redoc.standalone.js'), 'text/javascript');
    }

    private function file(string $path, string $type): BinaryFileResponse
    {
        abort_unless(is_file($path), 404);

        return (new BinaryFileResponse($path, 200, ['Content-Type' => $type, 'Cache-Control' => 'no-store']))->setAutoEtag();
    }
}
