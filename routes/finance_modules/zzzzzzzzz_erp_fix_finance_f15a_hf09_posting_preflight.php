<?php

use App\Http\Controllers\Api\V1\Finance\FinanceF15AHf09LocalPostingPreflightController;
use Illuminate\Support\Facades\Route;

// No alternative POST writer. Actual actions remain protected by existing GP routes.
Route::get('api/v1/finance/general-posting/f15a-hf09/{id}/preflight', FinanceF15AHf09LocalPostingPreflightController::class)
    ->middleware(['api', 'auth:sanctum', 'permission_or_snapshot:finance.general_posting.view', 'throttle:30,1'])
    ->whereUlid('id')
    ->name('finance.f15a.hf09.preflight');
