<?php

use App\Http\Controllers\Ai\AiImageExtractionController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| AI Image Analysis & Interactive Form-Extraction-to-Save API Routes
|--------------------------------------------------------------------------
| Automatically prefixed with `/api` via bootstrap/app.php.
| Every endpoint enforces strict zero-bypass fresh-DB RBAC via
| ImageExtractionPermissionGuard (no is_super_admin shortcut).
*/
Route::middleware(['auth:sanctum', 'check.ai.segment:chat'])->prefix('ai/image-extract')->group(function () {
    Route::get('/modules', [AiImageExtractionController::class, 'modules']);
    Route::post('/analyze', [AiImageExtractionController::class, 'analyze']);
    Route::get('/options/{module}', [AiImageExtractionController::class, 'options']);
    Route::post('/save', [AiImageExtractionController::class, 'save']);
});
