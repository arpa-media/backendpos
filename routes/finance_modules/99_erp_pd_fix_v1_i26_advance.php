<?php

use App\Http\Controllers\Api\V1\Finance\ErpPdFixV1I26AdvanceController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/finance/erp-pd-i26')->middleware(['api','auth:sanctum'])->group(function ():void {
    Route::get('/requests',[ErpPdFixV1I26AdvanceController::class,'queue'])
        ->middleware('permission_or_snapshot:finance.purchasing_posting.view');
    Route::get('/requests/{id}',[ErpPdFixV1I26AdvanceController::class,'detail'])
        ->middleware('permission_or_snapshot:finance.purchasing_posting.view')->whereUlid('id');
    Route::get('/requests/{id}/proof',[ErpPdFixV1I26AdvanceController::class,'proof'])
        ->middleware('permission_or_snapshot:finance.purchasing_posting.view')->whereUlid('id');
    Route::post('/requests/{id}/advance-draft',[ErpPdFixV1I26AdvanceController::class,'draft'])
        ->middleware('permission_or_snapshot:finance.purchasing_posting.post,finance.purchasing_posting.create')->whereUlid('id');
});
