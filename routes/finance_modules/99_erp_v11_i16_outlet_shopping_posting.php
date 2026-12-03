<?php

use App\Http\Controllers\Api\V1\Finance\I16OutletShoppingPostingController as I16;
use Illuminate\Support\Facades\Route;

// Reuse existing Finance Purchasing/General Posting Access Matrix. Never grant permissions by installing I16.
Route::prefix('api/v1/finance/outlet-shopping/v11')->middleware(['api','auth:sanctum'])->group(function():void{
    Route::get('/orders',[I16::class,'list'])->middleware('permission_or_snapshot:finance.purchasing_posting.view');
    Route::get('/orders/{id}/documents',[I16::class,'documents'])->middleware('permission_or_snapshot:finance.purchasing_posting.view');
    Route::get('/maps',[I16::class,'maps'])->middleware('permission_or_snapshot:finance.purchasing_posting.view');
    Route::post('/maps',[I16::class,'saveMap'])->middleware('permission_or_snapshot:finance.purchasing_posting.manage_mapping,finance.general_posting.update');
    Route::post('/preview',[I16::class,'preview'])->middleware('permission_or_snapshot:finance.purchasing_posting.view');
    Route::post('/draft',[I16::class,'stage'])->middleware('permission_or_snapshot:finance.purchasing_posting.create,finance.general_posting.create');
    Route::get('/events/{eventId}/proof',[I16::class,'proof'])->middleware('permission_or_snapshot:finance.purchasing_posting.view');
});
