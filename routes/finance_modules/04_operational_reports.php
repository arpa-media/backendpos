<?php

use App\Http\Controllers\Api\V1\Finance\FinanceExpenseReportController;
use App\Http\Controllers\Api\V1\Finance\FinanceOverhandleReportController;
use Illuminate\Support\Facades\Route;

// I20: finance-only operational ledger endpoints, same Sanctum + Access Matrix.
require __DIR__ . '/29_i20_outlet_cash_operations.php';

Route::prefix('api/v1/finance')
    ->middleware(['api', 'auth:sanctum'])
    ->group(function (): void {
        Route::prefix('reports/overhandle')->group(function (): void {
            Route::get('/', [FinanceOverhandleReportController::class, 'index'])
                ->middleware('permission_or_snapshot:report.overhandle.view')
                ->name('finance.iter04.overhandle.index');
            // I17: indexed, read-only daily completion matrix, no snapshot hydration.
            Route::get('/review', [\App\Http\Controllers\Api\V1\Finance\FinanceOverhandleReviewI17Controller::class, 'index'])
                ->middleware('permission_or_snapshot:report.overhandle.view')
                ->name('finance.i17.overhandle.review');
            Route::get('/snapshot', [FinanceOverhandleReportController::class, 'snapshot'])
                ->middleware('permission_or_snapshot:report.overhandle.view,report.overhandle.create,report.overhandle.update')
                ->name('finance.iter04.overhandle.snapshot');
            Route::post('/', [FinanceOverhandleReportController::class, 'store'])
                ->middleware('permission_or_snapshot:report.overhandle.create,report.overhandle.update')
                ->name('finance.iter04.overhandle.store');
            Route::get('/reconciliation-source', [FinanceOverhandleReportController::class, 'reconciliationSource'])
                ->middleware('permission_or_snapshot:report.overhandle.view')
                ->name('finance.iter04.overhandle.reconciliation-source');
        });

        Route::prefix('reports/expense')->group(function (): void {
            Route::get('/', [FinanceExpenseReportController::class, 'index'])
                ->middleware('permission_or_snapshot:report.expense_request.view')
                ->name('finance.iter04.expense.index');
            // I19: read-only completeness matrix and explicit zero-expense declaration.
            Route::get('/review', [\App\Http\Controllers\Api\V1\Finance\FinancePettyCashReviewI19Controller::class, 'index'])
                ->middleware('permission_or_snapshot:report.expense_request.view')
                ->name('finance.i19.petty-cash.review');
            Route::post('/review/confirm-nil', [\App\Http\Controllers\Api\V1\Finance\FinancePettyCashReviewI19Controller::class, 'confirmNil'])
                ->middleware('permission_or_snapshot:report.expense_request.create,report.expense_request.update')
                ->name('finance.i19.petty-cash.confirm-nil');
            Route::delete('/review/confirm-nil', [\App\Http\Controllers\Api\V1\Finance\FinancePettyCashReviewI19Controller::class, 'revokeNil'])
                ->middleware('permission_or_snapshot:report.expense_request.create,report.expense_request.update')
                ->name('finance.i19.petty-cash.revoke-nil');
            Route::get('/preview', [FinanceExpenseReportController::class, 'preview'])
                ->middleware('permission_or_snapshot:report.expense_request.view')
                ->name('finance.iter04.expense.preview');
            Route::get('/coa-options', [FinanceExpenseReportController::class, 'coaOptions'])
                ->middleware('permission_or_snapshot:report.expense_request.view,report.expense_request.create,report.expense_request.update')
                ->name('finance.iter04.expense.coa-options');
            // I18: direct balance mutation is Finance-only; requesters must use balance-requests API.
            Route::put('/header', [FinanceExpenseReportController::class, 'storeHeader'])
                ->middleware('permission_or_snapshot:finance.expense_report.post')
                ->name('finance.iter04.expense.header');
            Route::post('/items', [FinanceExpenseReportController::class, 'storeItem'])
                ->middleware('permission_or_snapshot:report.expense_request.create')
                ->name('finance.iter04.expense.items.store');
            Route::put('/items/{item}', [FinanceExpenseReportController::class, 'updateItem'])
                ->middleware('permission_or_snapshot:report.expense_request.update')
                ->name('finance.iter04.expense.items.update');
            Route::delete('/items/{item}', [FinanceExpenseReportController::class, 'destroyItem'])
                ->middleware('permission_or_snapshot:report.expense_request.delete')
                ->name('finance.iter04.expense.items.destroy');
        });
    });
