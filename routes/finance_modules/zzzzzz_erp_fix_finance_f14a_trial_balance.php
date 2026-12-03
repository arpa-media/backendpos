<?php

use App\Http\Controllers\Api\V1\Finance\FinanceF14TrialBalanceController as F14;
use Illuminate\Support\Facades\Route;

// Existing Balance Sheet visibility covers Trial Balance; no new Access Matrix item.
Route::prefix('api/v1/finance/f14')->middleware(['api','auth:sanctum'])->group(function():void {
    Route::get('/trial-balance',[F14::class,'index'])
        ->middleware('permission_or_snapshot:finance.balance_sheet.view');
});
