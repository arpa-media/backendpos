<?php

use App\Http\Controllers\Api\V1\Finance\ErpCoaFinanceV1I07SalesReconciliationController as I07;
use Illuminate\Support\Facades\Route;

// Reuse /finance/reconciliation existing Access Matrix, no new Spatie grants.
// There is NO POST, stage, finalize, reopen, or mutation endpoint in this patch.
Route::prefix('api/v1/finance/v1/i07/sales-reconciliation')
    ->middleware(['api', 'auth:sanctum', 'permission_or_snapshot:finance.reconciliation.view'])
    ->group(function (): void {
        Route::get('/options', [I07::class, 'options'])->name('finance.coa-finance.v1.i07.options');
        Route::get('/list', [I07::class, 'index'])->name('finance.coa-finance.v1.i07.list');
        Route::get('/preview/{id}', [I07::class, 'preview'])->whereUlid('id')
            ->name('finance.coa-finance.v1.i07.preview');
    });
