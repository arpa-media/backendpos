<?php

use App\Http\Controllers\Api\V1\Finance\FinanceF11StockShoppingController as F11;
use Illuminate\Support\Facades\Route;

// Existing Purchasing Posting and General Posting Matrix/Spatie permissions.
// Finance VIEW across PT; mutation authorization is still outlet-scoped.
Route::prefix('api/v1/finance/stock-shopping/f11')->middleware(['api','auth:sanctum'])->group(function():void{
    Route::get('/workspace',[F11::class,'workspace'])
        ->middleware('permission_or_snapshot:finance.purchasing_posting.view');
    Route::get('/documents/{kind}/{id}',[F11::class,'details'])
        ->middleware('permission_or_snapshot:finance.purchasing_posting.view');
    Route::get('/mappings',[F11::class,'mappings'])
        ->middleware('permission_or_snapshot:finance.purchasing_posting.view');
    Route::post('/mappings',[F11::class,'saveMapping'])
        ->middleware(['permission_or_snapshot:finance.purchasing_posting.manage_mapping',
            'permission_or_snapshot:finance.general_posting.update']);
    Route::post('/preview',[F11::class,'preview'])
        ->middleware('permission_or_snapshot:finance.purchasing_posting.view');
    Route::post('/draft',[F11::class,'draft'])
        ->middleware(['permission_or_snapshot:finance.purchasing_posting.create',
            'permission_or_snapshot:finance.general_posting.create']);
});
