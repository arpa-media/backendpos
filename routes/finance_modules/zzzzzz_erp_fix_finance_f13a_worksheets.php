<?php

use App\Http\Controllers\Api\V1\Finance\FinanceF13WorksheetController as F13;
use Illuminate\Support\Facades\Route;

// Reuse existing report VIEW permissions and Access Matrix fallback, no new menu.
Route::prefix('api/v1/finance/f13')->middleware(['api','auth:sanctum'])->group(function (): void {
    foreach ([
        'profit-loss' => ['profitLoss','finance.profit_loss.view'],
        'balance-sheet' => ['balanceSheet','finance.balance_sheet.view'],
        'cash-flow' => ['cashFlow','finance.cash_flow.view'],
    ] as $name => [$action,$permission]) {
        Route::get($name.'/options',[F13::class,'options'])->middleware('permission_or_snapshot:'.$permission);
        Route::get($name,[F13::class,$action])->middleware('permission_or_snapshot:'.$permission);
    }
});
