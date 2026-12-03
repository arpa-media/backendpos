<?php

use App\Http\Controllers\Api\V1\Finance\I18PettyCashPostingController as I18;
use Illuminate\Support\Facades\Route;

// Reuse the existing Finance Expense Report + General Posting matrix; never auto-grant.
Route::prefix('api/v1/finance/petty-cash/v11')->middleware(['api','auth:sanctum'])->group(function():void {
    Route::get('/sources',[I18::class,'sources'])->middleware('permission_or_snapshot:finance.expense_report.view');
    Route::get('/maps',[I18::class,'maps'])->middleware('permission_or_snapshot:finance.expense_report.view');
    Route::post('/maps',[I18::class,'saveMap'])->middleware(['permission_or_snapshot:finance.expense_report.post','permission_or_snapshot:finance.general_posting.update']);
    Route::post('/preview',[I18::class,'preview'])->middleware('permission_or_snapshot:finance.expense_report.view');
    Route::post('/draft',[I18::class,'stage'])->middleware(['permission_or_snapshot:finance.expense_report.post','permission_or_snapshot:finance.general_posting.create']);
    Route::get('/balance',[I18::class,'balance'])->middleware('permission_or_snapshot:finance.expense_report.view');
    Route::post('/cash-count',[I18::class,'countCash'])->middleware('permission_or_snapshot:finance.expense_report.post');
});
