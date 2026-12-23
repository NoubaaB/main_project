<?php

use App\Http\Controllers\AuditCenterController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Stage 9C — Read-Only Audit Log Center API Routes
|--------------------------------------------------------------------------
| Automatically prefixed with `/api` via bootstrap/app.php.
| Uses `auth:sanctum` ONLY (never `check.permission:`).
| Every controller action enforces strict zero-bypass RBAC via
| AuditPermissionGuard (zero Admin / Super Admin bypass) and returns
| `Cache-Control: no-store, private` + `Pragma: no-cache`.
| Strictly GET-only: zero mutation or export endpoints exist here.
*/
Route::middleware(['auth:sanctum'])->prefix('audit')->group(function () {
    Route::get('/sources', [AuditCenterController::class, 'sources']);

    Route::get('/logs', [AuditCenterController::class, 'index']);

    Route::get('/logs/{source}/{id}', [AuditCenterController::class, 'show'])
        ->where('id', '[0-9]+');
});
