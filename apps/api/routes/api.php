<?php

use App\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

// Health checks live outside /api/v1 (async-cache-files.md 6.4) and are public.
Route::prefix('health')->group(function (): void {
    Route::get('live', [HealthController::class, 'live']);
    Route::get('ready', [HealthController::class, 'ready']);
});
