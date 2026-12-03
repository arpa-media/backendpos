<?php

use App\Http\Controllers\Api\V1\Finance\ErpCoaFinanceV1I09SettlementH1Controller as I09;
use Illuminate\Support\Facades\Route;

// Read-only source and preview; intentionally NO stage, post, unpost or reversal endpoint.
// Reuses existing Bank Settlement Access Matrix; no permission/menu mutation.
Route::prefix('api/v1/finance/v1/i09/settlement-h1')
    ->middleware(['api', 'auth:sanctum', 'permission_or_snapshot:finance.settlement.view'])
    ->group(function (): void {
        Route::get('/catalog', [I09::class, 'catalog'])
            ->name('finance.coa-finance.v1.i09.catalog');
        Route::get('/sources', [I09::class, 'sources'])
            ->name('finance.coa-finance.v1.i09.sources');
        Route::post('/preview', [I09::class, 'preview'])
            ->name('finance.coa-finance.v1.i09.preview');
    });
