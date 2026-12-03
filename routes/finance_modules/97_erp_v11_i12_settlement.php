<?php

use App\Http\Controllers\Api\V1\Finance\I12BankSettlementController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/finance/settlements/v11')->middleware(['api','auth:sanctum'])->group(function():void {
    Route::get('/sources',[I12BankSettlementController::class,'sources'])->middleware('permission_or_snapshot:finance.settlement.view')->name('finance.v11.i12.sources');
    Route::get('/batches',[I12BankSettlementController::class,'batches'])->middleware('permission_or_snapshot:finance.settlement.view')->name('finance.v11.i12.batches');
    Route::get('/batches/{id}',[I12BankSettlementController::class,'show'])->middleware('permission_or_snapshot:finance.settlement.view')->name('finance.v11.i12.show');
    Route::get('/batches/{id}/attachment',[I12BankSettlementController::class,'download'])->middleware('permission_or_snapshot:finance.settlement.view')->name('finance.v11.i12.download');
    Route::post('/preview',[I12BankSettlementController::class,'preview'])->middleware('permission_or_snapshot:finance.settlement.create')->name('finance.v11.i12.preview');
    Route::post('/stage',[I12BankSettlementController::class,'stage'])->middleware('permission_or_snapshot:finance.settlement.create')->name('finance.v11.i12.stage');
});
