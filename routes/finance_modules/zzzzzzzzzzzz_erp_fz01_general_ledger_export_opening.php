<?php

use App\Http\Controllers\Api\V1\Finance\FinanceFz01LedgerController;
use Illuminate\Support\Facades\Route;

// Existing permissions: no auto-grant, no new sidebar menu.
Route::prefix('api/v1/finance/general-ledger/fz01')
    ->middleware(['api', 'auth:sanctum', 'permission_or_snapshot:finance.general_ledger.view'])
    ->group(function (): void {
        Route::get('/account/xlsx', [FinanceFz01LedgerController::class, 'excel'])
            ->middleware('throttle:12,1')->name('finance.fz01.gl.account.xlsx');
        Route::get('/account/print', [FinanceFz01LedgerController::class, 'printable'])
            ->middleware('throttle:12,1')->name('finance.fz01.gl.account.print');
        Route::get('/opening/options', [FinanceFz01LedgerController::class, 'openingOptions'])
            ->name('finance.fz01.gl.opening.options');
        Route::post('/opening/draft', [FinanceFz01LedgerController::class, 'openingDraft'])
            ->middleware(['permission_or_snapshot:finance.general_posting.create', 'throttle:6,1'])
            ->name('finance.fz01.gl.opening.draft');
    });
