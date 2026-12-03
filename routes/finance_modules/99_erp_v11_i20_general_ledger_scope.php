<?php

use App\Http\Controllers\Api\V1\Finance\I20GeneralLedgerScopeController;
use Illuminate\Support\Facades\Route;

// Read-only. Uses exactly the existing GL access permission (Spatie / Access Matrix).
Route::prefix('api/v1/finance/general-ledger/i20')
    ->middleware(['api', 'auth:sanctum', 'permission_or_snapshot:finance.general_ledger.view'])
    ->group(function (): void {
        Route::get('scopes', [I20GeneralLedgerScopeController::class, 'summary'])->name('finance.v11.i20.gl.scopes');
        Route::get('lines', [I20GeneralLedgerScopeController::class, 'detail'])->name('finance.v11.i20.gl.lines');
    });
