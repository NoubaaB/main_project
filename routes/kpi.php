<?php

use App\Http\Controllers\KpiDashboardController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Stage 9B — Permission-Aware KPI Dashboard API Routes (Read-Only)
|--------------------------------------------------------------------------
| Automatically prefixed with `/api` via bootstrap/app.php.
| Every controller action enforces strict zero-bypass RBAC via
| KpiPermissionGuard::assertPermission() (no Super Admin shortcut).
*/
Route::middleware(['auth:sanctum'])->prefix('kpi')->group(function () {
    Route::get('/overview', [KpiDashboardController::class, 'overview']);

    Route::get('/kpis/{kpiId}', [KpiDashboardController::class, 'show'])
        ->where('kpiId', '[^/]+');

    Route::get('/drill-down/{kpiId}', [KpiDashboardController::class, 'drillDown'])
        ->where('kpiId', '[^/]+');
});
