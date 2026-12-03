<?php

use App\Http\Controllers\Api\V1\Finance\I15StockRequestPostingController as I15;
use Illuminate\Support\Facades\Route;

// Same Finance Purchasing & General Posting permission matrix; no new public grants.
Route::prefix('api/v1/finance/stock-request/v11')->middleware(['api','auth:sanctum'])->group(function():void{
    Route::get('/requests',[I15::class,'list'])->middleware('permission_or_snapshot:finance.purchasing_posting.view');
    Route::get('/requests/{id}/documents',[I15::class,'documents'])->middleware('permission_or_snapshot:finance.purchasing_posting.view');
    Route::get('/maps',[I15::class,'maps'])->middleware('permission_or_snapshot:finance.purchasing_posting.view');
    Route::post('/maps',[I15::class,'saveMap'])->middleware('permission_or_snapshot:finance.purchasing_posting.manage_mapping,finance.general_posting.update');
    Route::get('/preview',[I15::class,'preview'])->middleware('permission_or_snapshot:finance.purchasing_posting.view');
    Route::post('/draft',[I15::class,'stage'])->middleware('permission_or_snapshot:finance.purchasing_posting.create,finance.general_posting.create');
});
