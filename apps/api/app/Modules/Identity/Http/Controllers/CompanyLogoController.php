<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Files\Branding\LogoUploads;
use App\Modules\Identity\Actions\ConfirmCompanyLogo;
use App\Modules\Identity\Actions\DeliverCompanyLogo;
use App\Modules\Identity\Actions\RemoveCompanyLogo;
use App\Modules\Identity\Http\Requests\LogoConfirmRequest;
use App\Modules\Identity\Http\Requests\LogoUploadRequest;
use App\Modules\Identity\Http\Resources\CompanyResource;
use App\Support\Http\Instant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class CompanyLogoController extends Controller
{
    public function show(DeliverCompanyLogo $logo): Response
    {
        $response = $logo->handle();
        // The proxy hides what the storage says and adds its own, so this is the copy the contract documents for the API response.
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    public function uploadUrl(LogoUploadRequest $request, LogoUploads $logos): JsonResponse
    {
        $upload = $logos->issue((string) $request->validated('content_type'), (int) $request->validated('size_bytes'));

        return response()->json(['data' => [...$upload, 'expires_at' => Instant::format($upload['expires_at'])]], 201);
    }

    public function confirm(LogoConfirmRequest $request, ConfirmCompanyLogo $confirm): JsonResponse
    {
        return CompanyResource::make($confirm->handle((string) $request->validated('upload_id')))->response();
    }

    public function destroy(RemoveCompanyLogo $remove): Response
    {
        $remove->handle();

        return response()->noContent();
    }
}
