<?php

use App\Http\Controllers\Api\V1\Finance\FinanceF14BClosingParityController;
use Illuminate\Support\Facades\Route;

// Existing Balance Sheet permission in Access Matrix; read-only GET only.
Route::prefix('api/v1/finance/f14b')->middleware(['api','auth:sanctum'])->group(function (): void {
    Route::get('/closing-parity',[FinanceF14BClosingParityController::class,'index'])
        ->middleware('permission_or_snapshot:finance.balance_sheet.view');
});
