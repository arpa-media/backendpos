<?php

use App\Http\Controllers\Api\V1\Finance\FinanceF15AHf08LocalPeriodController;
use Illuminate\Support\Facades\Route;

// Finance TKJ GL: status is VIEW, mutation requires BOTH GP POST and REOPEN.
// Service itself blocks non-local/non-loopback/production, even if permission granted.
Route::prefix('api/v1/finance/general-ledger/f05/period-control')
    ->middleware(['api','auth:sanctum','permission_or_snapshot:finance.general_ledger.view'])
    ->group(function (): void {
        Route::get('/',[FinanceF15AHf08LocalPeriodController::class,'status'])
            ->name('finance.f15a.hf08.period.status');
        Route::post('/apply',[FinanceF15AHf08LocalPeriodController::class,'apply'])
            ->middleware(['permission_or_snapshot:finance.general_posting.post',
                'permission_or_snapshot:finance.general_posting.reopen', 'throttle:6,1'])
            ->name('finance.f15a.hf08.period.apply');
    });
