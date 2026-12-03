<?php

use App\Http\Controllers\Api\V1\Finance\I17HppCategoryPostingController as I17;
use Illuminate\Support\Facades\Route;

// Reuse Access Matrix / permissions of Finance COGS Posting and General Posting.
Route::prefix('api/v1/finance/hpp-posting/v11')->middleware(['api','auth:sanctum'])->group(function():void{
    Route::get('/sources',[I17::class,'list'])->middleware('permission_or_snapshot:finance.cogs_posting.view');
    Route::get('/info/{type}/{id}',[I17::class,'info'])->middleware('permission_or_snapshot:finance.cogs_posting.view');
    Route::get('/maps',[I17::class,'maps'])->middleware('permission_or_snapshot:finance.cogs_posting.view');
    Route::post('/maps',[I17::class,'saveMap'])->middleware(['permission_or_snapshot:finance.cogs_posting.manage_mapping','permission_or_snapshot:finance.general_posting.update']);
    Route::post('/preview',[I17::class,'preview'])->middleware('permission_or_snapshot:finance.cogs_posting.view');
    Route::post('/draft',[I17::class,'stage'])->middleware(['permission_or_snapshot:finance.cogs_posting.create','permission_or_snapshot:finance.general_posting.create']);
});
