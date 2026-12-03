<?php

use App\Http\Controllers\Api\V1\Finance\FinanceF15AHf05PtReaderController as Reader;
use Illuminate\Support\Facades\Route;

// Additive, local-only read endpoints. No production route override, no writes.
// Existing Finance Access Matrix/Spatie VIEW permissions remain authoritative.
Route::prefix('api/v1/finance/f15a-hf05')->middleware(['api','auth:sanctum'])->group(function():void {
    Route::get('/status',[Reader::class,'status'])
        ->middleware('permission_or_snapshot:finance.general_ledger.view');
    Route::get('/ledger',[Reader::class,'ledger'])
        ->middleware('permission_or_snapshot:finance.general_ledger.view');
    Route::get('/gp/{id}',[Reader::class,'gpJournal'])
        ->middleware('permission_or_snapshot:finance.general_posting.view');
    Route::get('/i12/sources',[Reader::class,'i12Sources'])
        ->middleware('permission_or_snapshot:finance.settlement.view');
    Route::get('/i17/revenue/{id}',[Reader::class,'i17Revenue'])
        ->middleware('permission_or_snapshot:finance.cogs_posting.view');
    foreach([
        'profit-loss'=>['profitLoss','finance.profit_loss.view'],
        'balance-sheet'=>['balanceSheet','finance.balance_sheet.view'],
        'cash-flow'=>['cashFlow','finance.cash_flow.view'],
    ] as $kind=>[$method,$permission]) {
        Route::get('/reports/'.$kind,[Reader::class,$method])->middleware('permission_or_snapshot:'.$permission);
    }
    Route::get('/parity',[Reader::class,'parity'])->middleware([
        'permission_or_snapshot:finance.balance_sheet.view',
        'permission_or_snapshot:finance.profit_loss.view',
        'permission_or_snapshot:finance.cash_flow.view',
    ]);
});
