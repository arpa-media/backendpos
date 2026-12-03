<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\PurchasingV2\FundRequestV2I16Controller as I16;
use Illuminate\Support\Facades\Route;

// Required only within existing authenticated /api/v1 route group (Sanctum + scope).
Route::prefix('purchasing-v2/i16/reimburse')->group(function():void {
    Route::get('queue',[I16::class,'queue']);
    Route::post('chambers/{slug}',[I16::class,'create'])->where('slug','[a-z-]+');
    Route::get('requests/{id}',[I16::class,'show'])->whereUlid('id');
    Route::put('requests/{id}',[I16::class,'update'])->whereUlid('id');
    Route::post('requests/{id}/documents',[I16::class,'upload'])->whereUlid('id');
    Route::get('requests/{id}/documents/{documentId}',[I16::class,'download'])->whereUlid('id')
        ->where('documentId','[0-9A-HJKMNP-TV-Z]{26}|payout');
    Route::post('requests/{id}/submit',[I16::class,'submit'])->whereUlid('id');
    Route::post('requests/{id}/reopen',[I16::class,'reopen'])->whereUlid('id');
    Route::post('requests/{id}/decision/{role}',[I16::class,'decide'])->whereUlid('id')->where('role','EXECUTIVE|GA|REVIEWER|APPROVER');
    Route::post('requests/{id}/payout',[I16::class,'payout'])->whereUlid('id');
    Route::post('requests/{id}/confirm-receipt',[I16::class,'confirm'])->whereUlid('id');
    Route::post('requests/{id}/resubmit-correction',[I16::class,'resubmit'])->whereUlid('id');
    Route::get('requests/{id}/receipt.pdf',[I16::class,'receipt'])->whereUlid('id');
});
