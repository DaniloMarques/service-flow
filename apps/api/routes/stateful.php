<?php

use App\Modules\Identity\Http\Controllers\ChangePasswordController;
use App\Modules\Identity\Http\Controllers\ForgotPasswordController;
use App\Modules\Identity\Http\Controllers\KeepAliveController;
use App\Modules\Identity\Http\Controllers\LoginController;
use App\Modules\Identity\Http\Controllers\LogoutController;
use App\Modules\Identity\Http\Controllers\MeController;
use App\Modules\Identity\Http\Controllers\RegisterCompanyController;
use App\Modules\Identity\Http\Controllers\ResetPasswordController;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Controllers\CsrfCookieController;

// Loaded inside the "stateful" middleware group (bootstrap/app.php): cookies, session and CSRF protection.

// Sanctum SPA step 1 (conventions.md 8.2). Registered here, not by the package, so that it runs in this group.
Route::get('sanctum/csrf-cookie', [CsrfCookieController::class, 'show'])->name('sanctum.csrf-cookie');

Route::prefix('api/v1/auth')->group(function (): void {
    // Public routes (BR-PER-01): the closed list of auth-authz.md 1 that belongs to this package.
    Route::post('login', LoginController::class)->name('auth.login');
    Route::post('register-company', RegisterCompanyController::class)->name('auth.register-company');
    Route::post('forgot-password', ForgotPasswordController::class)->name('auth.forgot-password');
    Route::post('reset-password', ResetPasswordController::class)->name('auth.reset-password');

    // Signed in, no specific permission: `auth` (401), `limit` (per user 429), `tenant` (active link, role, context).
    Route::middleware(['auth', 'limit:api-authenticated', 'tenant'])->group(function (): void {
        Route::post('logout', LogoutController::class)->name('auth.logout');
        Route::get('me', [MeController::class, 'show'])->name('auth.me');
        Route::patch('me', [MeController::class, 'update'])->name('auth.me.update');
        Route::put('me/password', ChangePasswordController::class)->name('auth.me.password');
        Route::post('session/keep-alive', KeepAliveController::class)->name('auth.session.keep-alive');
    });
});
