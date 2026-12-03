<?php

use App\Http\Controllers\Api\V1\Finance\FinanceF15ALocalLaneController;
use Illuminate\Support\Facades\Route;

// Additive read-only lane indicator; POST/REOPEN reuse existing GP endpoints and permissions.
Route::prefix('api/v1/finance/f15a')->middleware(['api','auth:sanctum'])->group(function (): void {
    Route::get('/local-lane',FinanceF15ALocalLaneController::class)
        ->middleware('permission_or_snapshot:finance.general_posting.view');
});
