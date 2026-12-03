<?php

use App\Http\Controllers\Api\V1\Finance\ErpCoaFinanceV1I08SettlementMappingController as I08;
use Illuminate\Support\Facades\Route;

// Uses the existing Bank Settlement and Chart of Accounts Access Matrix rows.
// No I08 route can post a settlement, journal, reversal, or bank transaction.
Route::prefix('api/v1/finance/v1/i08/settlement-mapping')
    ->middleware(['api', 'auth:sanctum'])
    ->group(function (): void {
        Route::get('/catalog', [I08::class, 'catalog'])
            ->middleware('permission_or_snapshot:finance.settlement.view')
            ->name('finance.coa-finance.v1.i08.catalog');
        Route::get('/export', [I08::class, 'export'])
            ->middleware('permission_or_snapshot:finance.settlement.view')
            ->name('finance.coa-finance.v1.i08.export');
        Route::post('/import/preview', [I08::class, 'importPreview'])
            ->middleware('permission_or_snapshot:finance.settlement.view')
            ->name('finance.coa-finance.v1.i08.import.preview');
        Route::post('/manual/preview', [I08::class, 'manualPreview'])
            ->middleware('permission_or_snapshot:finance.settlement.view')
            ->name('finance.coa-finance.v1.i08.manual.preview');
        Route::post('/commit', [I08::class, 'commit'])
            ->middleware(['permission_or_snapshot:finance.settlement.update',
                'permission_or_snapshot:finance.coa.update'])
            ->name('finance.coa-finance.v1.i08.commit');
    });
