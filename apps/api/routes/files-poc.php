<?php

use App\Modules\Files\Poc\PocAttachmentController;
use Illuminate\Support\Facades\Route;

// PROOF ONLY. Loaded by FilesServiceProvider inside the "stateful" group, and only while FILES_POC_ROUTES is on
// outside production. The real route (`/work-orders/{id}/attachments/{id}/content`) is MVP.
Route::get('api/v1/poc/attachments/{attachment}/content', [PocAttachmentController::class, 'content'])
    ->middleware(['auth', 'limit:api-authenticated', 'tenant', 'permission:work_orders.view'])
    ->name('poc.attachments.content');
