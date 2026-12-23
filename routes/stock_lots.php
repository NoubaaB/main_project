<?php

use App\Http\Controllers\StockLotController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum'])->prefix('stock-lots')->group(function () {
    Route::get('/', [StockLotController::class, 'index']);
    Route::get('/selectable', [StockLotController::class, 'selectable']);
    Route::get('/daily-report', [StockLotController::class, 'dailyReport']);
    Route::get('/reconciliation', [StockLotController::class, 'reconciliation']);
    Route::get('/{balance}/movements', [StockLotController::class, 'movements'])->whereNumber('balance');

    Route::post('/entry', [StockLotController::class, 'storeEntry']);
    Route::post('/exit', [StockLotController::class, 'storeExit']);
    Route::post('/adjustment', [StockLotController::class, 'storeAdjustment']);
    Route::post('/movements/{movement}/reverse', [StockLotController::class, 'reverseMovement'])->whereNumber('movement');
});
