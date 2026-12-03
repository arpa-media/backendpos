<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\PurchasingV2\FundRequestV2I14Controller as I14;
use Illuminate\Support\Facades\Route;

// Included by existing /api/v1 auth:sanctum route group.
Route::prefix('purchasing-v2/i14')->group(function():void {
    Route::get('finance/{role}/queue',[I14::class,'queue'])->whereIn('role',['reviewer','approver','settlement']);
    Route::get('requests/{requestId}',[I14::class,'show'])->whereUlid('requestId');
    Route::post('finance/reviewer/requests/{requestId}/prepare-equal',[I14::class,'prepare'])->whereUlid('requestId');
    Route::post('finance/reviewer/requests/{requestId}/review',[I14::class,'review'])->whereUlid('requestId');
    Route::post('finance/approver/requests/{requestId}/decide',[I14::class,'decide'])->whereUlid('requestId');
    Route::post('finance/approver/requests/{requestId}/settle',[I14::class,'settle'])->whereUlid('requestId');
    Route::get('requests/{requestId}/gr.pdf',[I14::class,'gr'])->whereUlid('requestId');
});
