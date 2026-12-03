<?php

use App\Http\Controllers\Api\V1\Finance\FinanceF05V11LedgerController;
use Illuminate\Support\Facades\Route;

// Existing Finance General Ledger Access Matrix permission; no new menu/grants.
Route::prefix('api/v1/finance/general-ledger/f05')
    ->middleware(['api', 'auth:sanctum', 'permission_or_snapshot:finance.general_ledger.view'])
    ->group(function (): void {
        Route::get('/options', [FinanceF05V11LedgerController::class, 'options'])->name('finance.f05.gl.options');
        Route::get('/overview', [FinanceF05V11LedgerController::class, 'overview'])->name('finance.f05.gl.overview');
        Route::get('/outlets', [FinanceF05V11LedgerController::class, 'outlets'])->name('finance.f05.gl.outlets');
        Route::get('/transactions', [FinanceF05V11LedgerController::class, 'transactions'])->name('finance.f05.gl.transactions');
        Route::get('/journals/{id}', [FinanceF05V11LedgerController::class, 'journal'])->name('finance.f05.gl.journal');
    });
