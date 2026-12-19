<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Actions\SignOut;
use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class LogoutController extends Controller
{
    public function __invoke(Request $request, SignOut $signOut): Response
    {
        /** @var User $user */
        $user = $request->user();
        $signOut->handle($request, $user);

        return response()->noContent();
    }
}
