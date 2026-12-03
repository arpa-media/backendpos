<?php

use App\Http\Controllers\Api\V1\Finance\FinanceF15AHf07ReadinessController;
use Illuminate\Support\Facades\Route;

// Read-only; no mutation permission bypass, no active finance route override.
Route::prefix('api/v1/finance/f15a-hf07')->middleware(['api','auth:sanctum'])->group(function (): void {
    Route::get('/readiness', [FinanceF15AHf07ReadinessController::class, 'readiness'])
        ->middleware('permission_or_snapshot:finance.general_posting.view');
});
