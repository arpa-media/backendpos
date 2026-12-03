<?php

use App\Http\Controllers\Api\V1\Finance\I17ReaderCutoverController;
use Illuminate\Support\Facades\Route;

// Additive, gated pilot routes only. Existing Finance reports/XLSX endpoints untouched.
Route::prefix('api/v1/finance/erp-ra-i17')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'throttle:6,1'])
    ->group(static function (): void {
        Route::get('/status', [I17ReaderCutoverController::class, 'status']);
        Route::get('/gate', [I17ReaderCutoverController::class, 'audit']);
        Route::get('/pilot/{report}', [I17ReaderCutoverController::class, 'preview'])
            ->where('report', 'profit-loss|balance-sheet|cash-flow');
        Route::post('/prepare', [I17ReaderCutoverController::class, 'prepare']);
        Route::post('/activate', [I17ReaderCutoverController::class, 'activate']);
        Route::post('/disable', [I17ReaderCutoverController::class, 'disable']);
    });
