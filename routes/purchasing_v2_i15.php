<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\PurchasingV2\FundRequestV2I15Controller as I15;
use Illuminate\Support\Facades\Route;

// Inherited auth:sanctum middleware from /api/v1 routes/api.php
Route::prefix('purchasing-v2/i15')->group(function():void {
    Route::get('ga/queue',[I15::class,'queue']);
    Route::get('requests/{requestId}',[I15::class,'show'])->whereUlid('requestId');
    Route::post('ga/requests/{requestId}/decide',[I15::class,'decide'])->whereUlid('requestId');
    Route::post('requester/requests/{requestId}/reopen',[I15::class,'reopen'])->whereUlid('requestId');
    Route::post('requester/requests/{requestId}/confirm-completion',[I15::class,'confirm'])->whereUlid('requestId');
});
