<?php

use App\Http\Controllers\Api\V1\Finance\I10CompanyGeneralPostingController as I10;
use Illuminate\Support\Facades\Route;

// Additive endpoints. Existing General Posting APIs and historical GL stay intact.
Route::prefix('api/v1/finance/v11-general-posting')->middleware(['api','auth:sanctum'])->group(function():void{
    Route::get('/options',[I10::class,'options'])->middleware('permission_or_snapshot:finance.general_posting.view')->name('finance.v11i10.options');
    Route::get('/',[I10::class,'index'])->middleware('permission_or_snapshot:finance.general_posting.view')->name('finance.v11i10.index');
    Route::post('/preview',[I10::class,'preview'])->middleware('permission_or_snapshot:finance.general_posting.view')->name('finance.v11i10.preview');
    Route::post('/stage',[I10::class,'stage'])->middleware('permission_or_snapshot:finance.general_posting.create')->name('finance.v11i10.stage');
    Route::get('/{id}',[I10::class,'show'])->middleware('permission_or_snapshot:finance.general_posting.view')->name('finance.v11i10.show');
    Route::put('/{id}/lines',[I10::class,'correct'])->middleware('permission_or_snapshot:finance.general_posting.update')->name('finance.v11i10.correct');
    Route::post('/{id}/post',[I10::class,'post'])->middleware('permission_or_snapshot:finance.general_posting.post,finance.general_posting.update')->name('finance.v11i10.post');
    Route::post('/{id}/unpost',[I10::class,'reopen'])->middleware('permission_or_snapshot:finance.general_posting.reopen,finance.general_posting.update')->name('finance.v11i10.reopen');
    Route::delete('/{id}',[I10::class,'destroy'])->middleware('permission_or_snapshot:finance.general_posting.delete')->name('finance.v11i10.destroy');
});
