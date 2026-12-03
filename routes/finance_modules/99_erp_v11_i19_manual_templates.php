<?php

use App\Http\Controllers\Api\V1\Finance\I19ManualJournalController as I19;
use Illuminate\Support\Facades\Route;

// Existing General Posting Access Matrix. No privilege auto-grants and no scheduler.
Route::prefix('api/v1/finance/manual-journal/v11')->middleware(['api','auth:sanctum'])->group(function():void {
    Route::get('/options',[I19::class,'options'])->middleware('permission_or_snapshot:finance.general_posting.view');
    Route::get('/templates',[I19::class,'templates'])->middleware('permission_or_snapshot:finance.general_posting.view');
    Route::post('/templates',[I19::class,'saveTemplate'])->middleware(['permission_or_snapshot:finance.general_posting.create','permission_or_snapshot:finance.general_posting.update']);
    Route::put('/templates/{id}',[I19::class,'saveTemplate'])->middleware('permission_or_snapshot:finance.general_posting.update');
    Route::delete('/templates/{id}',[I19::class,'deactivate'])->middleware('permission_or_snapshot:finance.general_posting.update');
    Route::post('/preview',[I19::class,'preview'])->middleware('permission_or_snapshot:finance.general_posting.view');
    Route::post('/draft',[I19::class,'stage'])->middleware('permission_or_snapshot:finance.general_posting.create');
    Route::get('/history',[I19::class,'history'])->middleware('permission_or_snapshot:finance.general_posting.view');
});
