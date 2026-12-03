<?php

use App\Http\Controllers\Api\V1\Finance\ErpCoaFinanceV1I06BridgeController as I06;
use Illuminate\Support\Facades\Route;

// Reuses existing General Posting Access Matrix row; no new menu/grants.
// Crosswalk PROPOSED is non-postable. No endpoint to arm a GL cutover.
Route::prefix('api/v1/finance/v1/i06/bridge')->middleware(['api', 'auth:sanctum'])->group(function (): void {
    Route::get('/catalog', [I06::class, 'catalog'])
        ->middleware('permission_or_snapshot:finance.general_posting.view')
        ->name('finance.coa-finance.v1.i06.catalog');
    Route::get('/history-sample', [I06::class, 'history'])
        ->middleware('permission_or_snapshot:finance.general_posting.view')
        ->name('finance.coa-finance.v1.i06.history-sample');
    Route::post('/preview', [I06::class, 'preview'])
        ->middleware('permission_or_snapshot:finance.general_posting.view')
        ->name('finance.coa-finance.v1.i06.preview');
    Route::post('/crosswalk/propose', [I06::class, 'propose'])
        ->middleware(['permission_or_snapshot:finance.coa.update',
            'permission_or_snapshot:finance.general_posting.update'])
        ->name('finance.coa-finance.v1.i06.crosswalk.propose');
});
