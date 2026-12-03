<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\PurchasingV2\FundRequestV2I11Controller as I11;
use Illuminate\Support\Facades\Route;

// Required from existing api.php inside the /api/v1 auth:sanctum group.
Route::prefix('purchasing-v2/i11')->group(function (): void {
    Route::get('finance/reviewer/queue',[I11::class,'reviewerQueue']);
    Route::get('finance/approver/queue',[I11::class,'approverQueue']);
    Route::get('requests/{requestId}',[I11::class,'show'])->whereUlid('requestId');
    Route::post('finance/reviewer/requests/{requestId}/propose',[I11::class,'propose'])->whereUlid('requestId');
    Route::post('finance/approver/requests/{requestId}/decide',[I11::class,'decide'])->whereUlid('requestId');
    Route::post('finance/reviewer/requests/{requestId}/release',[I11::class,'release'])->whereUlid('requestId');
    Route::post('requester/requests/{requestId}/confirm',[I11::class,'confirm'])->whereUlid('requestId');
    Route::get('requests/{requestId}/realization-documents/{documentId}',[I11::class,'realizationDocument'])
        ->whereUlid('requestId')->whereUlid('documentId');
    Route::get('requests/{requestId}/proof/{type}',[I11::class,'file'])
        ->whereUlid('requestId')->whereIn('type',['transfer','confirmation']);
});
