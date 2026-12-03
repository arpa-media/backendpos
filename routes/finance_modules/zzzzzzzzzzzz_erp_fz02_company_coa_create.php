<?php

use App\Http\Controllers\Api\V1\Finance\FinanceFz02CoaCreateController;
use Illuminate\Support\Facades\Route;

// Existing Finance Chart of Accounts Access Matrix row; no implicit role grants.
Route::prefix('api/v1/finance/company-chart-of-accounts/fz02')
    ->middleware(['api','auth:sanctum','outlet_scope'])
    ->group(function (): void {
        Route::get('/options',[FinanceFz02CoaCreateController::class,'options'])
            ->middleware('permission_or_snapshot:finance.coa.view')
            ->name('finance.fz02.coa.create.options');
        Route::post('/',[FinanceFz02CoaCreateController::class,'store'])
            ->middleware(['permission_or_snapshot:finance.coa.create','throttle:8,1'])
            ->name('finance.fz02.coa.store');
    });
