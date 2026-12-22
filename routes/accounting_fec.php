<?php

use App\Http\Controllers\AccountingFecController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Stage 8B — Accounting Ledger & FEC Export API Routes
|--------------------------------------------------------------------------
| Automatically prefixed with `/api` via bootstrap/app.php.
| Every controller action enforces strict zero-bypass RBAC via
| AccountingFecPermissionGuard::assertPermission() (no Super Admin shortcut).
*/
Route::middleware(['auth:sanctum'])->prefix('accounting/fec')->group(function () {
    Route::get('/overview', [AccountingFecController::class, 'overview']);

    Route::get('/entries', [AccountingFecController::class, 'entries']);
    Route::post('/entries/manual-od', [AccountingFecController::class, 'createManualOd']);
    Route::post('/entries/{fiscalYear}/{entryNumber}/validate', [AccountingFecController::class, 'validateEntry'])
        ->whereNumber('fiscalYear')
        ->whereNumber('entryNumber');
    Route::post('/entries/{fiscalYear}/{entryNumber}/reverse', [AccountingFecController::class, 'reverseEntry'])
        ->whereNumber('fiscalYear')
        ->whereNumber('entryNumber');
    Route::match(['put', 'patch', 'delete'], '/entries/{fiscalYear}/{entryNumber}', [AccountingFecController::class, 'rejectEntryMutation'])
        ->whereNumber('fiscalYear')
        ->whereNumber('entryNumber');

    Route::get('/accounts', [AccountingFecController::class, 'accounts']);
    Route::post('/accounts', [AccountingFecController::class, 'storeAccount']);
    Route::put('/accounts/{account}', [AccountingFecController::class, 'updateAccount'])
        ->whereNumber('account');

    Route::get('/mappings', [AccountingFecController::class, 'mappings']);
    Route::put('/mappings', [AccountingFecController::class, 'updateMappings']);
    Route::post('/mappings/confirm', [AccountingFecController::class, 'confirmMappings']);

    Route::get('/settings', [AccountingFecController::class, 'settings']);
    Route::put('/settings', [AccountingFecController::class, 'updateSettings']);

    Route::post('/backfill', [AccountingFecController::class, 'backfill']);
    Route::post('/opening-balances', [AccountingFecController::class, 'openingBalances']);

    Route::get('/export', [AccountingFecController::class, 'export']);
});
