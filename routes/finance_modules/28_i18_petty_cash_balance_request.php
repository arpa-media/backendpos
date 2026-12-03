<?php

use App\Http\Controllers\Api\V1\Finance\FinancePettyCashBalanceRequestI18Controller;
use Illuminate\Support\Facades\Route;

// I18: additive endpoints; existing report endpoints remain unchanged.
Route::prefix('api/v1/finance')
    ->middleware(['api', 'auth:sanctum'])
    ->group(function (): void {
        Route::prefix('reports/expense/balance-requests')->group(function (): void {
            Route::get('/', [FinancePettyCashBalanceRequestI18Controller::class, 'mine'])
                ->middleware('permission_or_snapshot:report.expense_request.view')
                ->name('finance.i18.petty-cash.requests.mine');
            Route::post('/', [FinancePettyCashBalanceRequestI18Controller::class, 'store'])
                ->middleware('permission_or_snapshot:report.expense_request.create,report.expense_request.update')
                ->name('finance.i18.petty-cash.requests.store');
        });
        Route::prefix('expense-report/balance-requests')->group(function (): void {
            Route::get('/', [FinancePettyCashBalanceRequestI18Controller::class, 'financeIndex'])
                ->middleware('permission_or_snapshot:finance.expense_report.view')
                ->name('finance.i18.petty-cash.requests.finance.index');
            Route::post('/{requestId}/decision', [FinancePettyCashBalanceRequestI18Controller::class, 'decide'])
                ->middleware('permission_or_snapshot:finance.expense_report.post')
                ->name('finance.i18.petty-cash.requests.finance.decision');
        });
    });
