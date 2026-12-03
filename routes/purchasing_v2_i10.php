<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\PurchasingV2\FundRequestV2I10Controller as I10;
use Illuminate\Support\Facades\Route;

// Included in the existing /api/v1 auth:sanctum group.
Route::prefix('purchasing-v2/i10')->group(function (): void {
    Route::get('requester/requests/{requestId}/realization',[I10::class,'show'])->whereUlid('requestId');
    Route::post('requester/requests/{requestId}/realization',[I10::class,'submit'])->whereUlid('requestId');
    Route::get('requester/requests/{requestId}/realization/documents/{documentId}',[I10::class,'document'])
        ->whereUlid('requestId')->whereUlid('documentId');
});
