<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Actions\SignUpCompany;
use App\Modules\Identity\Http\Requests\RegisterCompanyRequest;
use App\Modules\Identity\Http\Responses\MeResponse;
use Illuminate\Http\JsonResponse;

class RegisterCompanyController extends Controller
{
    public function __invoke(RegisterCompanyRequest $request, SignUpCompany $signUp, MeResponse $me): JsonResponse
    {
        /** @var array{company_name: string, name: string, email: string, password: string} $data */
        $data = $request->validated();
        [$owner] = $signUp->handle($request, $data);

        return $me->make($request, $owner, 201);
    }
}
