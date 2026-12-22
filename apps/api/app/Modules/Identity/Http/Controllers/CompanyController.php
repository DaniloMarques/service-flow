<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Actions\GetCompany;
use App\Modules\Identity\Actions\GetOnboardingProgress;
use App\Modules\Identity\Actions\UpdateCompanySettings;
use App\Modules\Identity\Http\Requests\UpdateCompanyRequest;
use App\Modules\Identity\Http\Resources\CompanyResource;
use Illuminate\Http\JsonResponse;

class CompanyController extends Controller
{
    public function show(GetCompany $company): JsonResponse
    {
        return CompanyResource::make($company->handle())->response();
    }

    public function update(UpdateCompanyRequest $request, UpdateCompanySettings $settings): JsonResponse
    {
        return CompanyResource::make($settings->handle($request->validated()))->response();
    }

    public function onboarding(GetOnboardingProgress $progress): JsonResponse
    {
        return response()->json(['data' => $progress->handle()]);
    }
}
