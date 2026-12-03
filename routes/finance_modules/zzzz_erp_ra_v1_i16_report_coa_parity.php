<?php

use App\Http\Controllers\Api\V1\Finance\I16FinanceReportParityController;
use Illuminate\Support\Facades\Route;

// Dedicated opt-in shadow audit; DOES NOT replace current finance/report endpoints.
Route::prefix('api/v1/finance/erp-ra-i16')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'throttle:8,1'])->group(static function (): void {
        Route::get('/report-parity', [I16FinanceReportParityController::class, 'audit'])
            ->name('finance.erp-ra.i16.report-parity');
        Route::get('/report-preview/{report}', [I16FinanceReportParityController::class, 'preview'])
            ->where('report', 'profit-loss|balance-sheet|cash-flow')
            ->name('finance.erp-ra.i16.report-preview');
        Route::get('/ledger-preview', [I16FinanceReportParityController::class, 'ledger'])
            ->name('finance.erp-ra.i16.ledger-preview');
    });
