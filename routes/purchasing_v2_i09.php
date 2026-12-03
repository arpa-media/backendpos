<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\PurchasingV2\FundRequestV2I09Controller as I09;
use Illuminate\Support\Facades\Route;

// Included inside the existing /api/v1 auth:sanctum group.
Route::prefix('purchasing-v2/i09')->group(function (): void {
    Route::get('finance/release/queue',[I09::class,'queue']);
    Route::get('finance/release/requests/{requestId}',[I09::class,'show'])->whereUlid('requestId');
    Route::post('finance/release/requests/{requestId}/confirm',[I09::class,'confirm'])->whereUlid('requestId');
    Route::get('finance/release/requests/{requestId}/proof',[I09::class,'proof'])->whereUlid('requestId');
    Route::get('requester/requests/{requestId}/readiness',[I09::class,'requesterReadiness'])->whereUlid('requestId');
});
