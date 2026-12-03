<?php

use App\Http\Controllers\Api\V1\Finance\I14FundExpenseController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/finance/fund-expense/v11')->middleware(['api','auth:sanctum'])->group(function():void {
    Route::get('/requests',[I14FundExpenseController::class,'list'])->middleware('permission_or_snapshot:finance.purchasing_posting.view');
    Route::get('/maps',[I14FundExpenseController::class,'maps'])->middleware('permission_or_snapshot:finance.purchasing_posting.view');
    Route::post('/maps',[I14FundExpenseController::class,'saveMap'])->middleware('permission_or_snapshot:finance.purchasing_posting.manage_mapping,finance.general_posting.update');
    Route::get('/requests/{id}/preview',[I14FundExpenseController::class,'preview'])->middleware('permission_or_snapshot:finance.purchasing_posting.view');
    Route::post('/requests/{id}/draft',[I14FundExpenseController::class,'stage'])->middleware('permission_or_snapshot:finance.purchasing_posting.post,finance.purchasing_posting.create');
});
