<?php

use App\Http\Controllers\Api\V1\Finance\FinanceF15AHf06I15ReaderGateController as Gate;
use Illuminate\Support\Facades\Route;

// New read-only local audit surface, no mutation route and no production route override.
Route::prefix('api/v1/finance/f15a-hf06')->middleware(['api','auth:sanctum'])->group(function ():void {
    Route::get('/status',[Gate::class,'status'])
        ->middleware('permission_or_snapshot:finance.general_posting.view');
    Route::get('/readiness',[Gate::class,'readiness'])->middleware([
        'permission_or_snapshot:finance.general_posting.view',
        'permission_or_snapshot:finance.general_ledger.view',
        'permission_or_snapshot:finance.balance_sheet.view',
    ]);
});
