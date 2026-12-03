<?php

use App\Http\Controllers\Api\V1\Finance\I13PayrollController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/finance/payroll-posting/v11')
    ->middleware(['api','auth:sanctum'])
    ->group(function():void {
        Route::get('/options',[I13PayrollController::class,'options'])->middleware('permission_or_snapshot:finance.payroll_posting.view');
        Route::get('/inbox',[I13PayrollController::class,'inbox'])->middleware('permission_or_snapshot:finance.payroll_posting.view');
        Route::get('/{id}/preview',[I13PayrollController::class,'preview'])->middleware('permission_or_snapshot:finance.payroll_posting.view');
        Route::get('/{id}/recipients',[I13PayrollController::class,'recipients'])->middleware('permission_or_snapshot:finance.payroll_posting.view');
        Route::post('/{id}/accrual',[I13PayrollController::class,'accrual'])->middleware('permission_or_snapshot:finance.payroll_posting.post');
        Route::post('/{id}/payments',[I13PayrollController::class,'payment'])->middleware('permission_or_snapshot:finance.payroll_posting.pay,finance.payroll_posting.update');
        Route::get('/{id}/payments',[I13PayrollController::class,'payments'])->middleware('permission_or_snapshot:finance.payroll_posting.view');
        Route::post('/maps',[I13PayrollController::class,'map'])->middleware('permission_or_snapshot:finance.general_posting.update');
    });
