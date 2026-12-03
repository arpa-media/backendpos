<?php

use App\Http\Controllers\Api\V1\Finance\FinanceOutletCashI20Controller;
use Illuminate\Support\Facades\Route;

// Only existing Finance Expense Report Access Matrix grants these capabilities.
Route::prefix('api/v1/finance/expense-report/cash-i20')
    ->middleware(['api', 'auth:sanctum'])
    ->group(function (): void {
        Route::get('/outlets', [FinanceOutletCashI20Controller::class, 'index'])
            ->middleware('permission_or_snapshot:finance.expense_report.view')
            ->name('finance.i20.cash.outlets');
        Route::post('/requests/{requestId}/fulfill', [FinanceOutletCashI20Controller::class, 'fulfill'])
            ->middleware('permission_or_snapshot:finance.expense_report.post')
            ->name('finance.i20.cash.fulfill');
        Route::post('/positions', [FinanceOutletCashI20Controller::class, 'recordPosition'])
            ->middleware('permission_or_snapshot:finance.expense_report.post')
            ->name('finance.i20.cash.positions');
    });
