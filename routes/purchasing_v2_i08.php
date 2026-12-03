<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\PurchasingV2\FundRequestV2I08Controller as I08;
use Illuminate\Support\Facades\Route;

// This file must be included INSIDE the existing v1 auth:sanctum / outlet_scope group.
Route::prefix('purchasing-v2/i08')->group(function (): void {
    Route::get('finance/approver/queue',[I08::class,'queue']);
    Route::get('finance/approver/requests/{requestId}',[I08::class,'show'])->whereUlid('requestId');
    Route::post('finance/approver/requests/{requestId}/decision',[I08::class,'decide'])->whereUlid('requestId');
    Route::get('finance/approver/requests/{requestId}/pr.pdf',[I08::class,'pr'])->whereUlid('requestId');
    Route::get('finance/approver/requests/{requestId}/documents/{attachmentId}',[I08::class,'attachment'])
        ->whereUlid('requestId')->whereUlid('attachmentId');
    Route::get('finance/rework/queue',[I08::class,'reworkQueue']);
    Route::get('finance/rework/requests/{requestId}',[I08::class,'reworkShow'])->whereUlid('requestId');
    Route::post('finance/rework/requests/{requestId}/ack',[I08::class,'rework'])->whereUlid('requestId');
    Route::get('requests/{requestId}/po.pdf',[I08::class,'po'])->whereUlid('requestId');
});
