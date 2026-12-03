<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\PurchasingV2\FundRequestV2I12Controller as I12;
use App\Http\Controllers\Api\V1\PurchasingV2\ErpPdFixV1I12Prv2LinesController as I12Lines;
use Illuminate\Support\Facades\Route;

// Included by api.php inside existing /api/v1 auth:sanctum group.
Route::prefix('purchasing-v2/i12')->group(function():void {
    Route::get('finance/reviewer/queue',[I12::class,'reviewerQueue']);
    Route::get('finance/approver/queue',[I12::class,'approverQueue']);
    Route::get('requests/{requestId}',[I12::class,'show'])->whereUlid('requestId');
    Route::post('finance/reviewer/requests/{requestId}/propose',[I12::class,'propose'])->whereUlid('requestId');
    Route::post('finance/approver/requests/{requestId}/decide',[I12::class,'decide'])->whereUlid('requestId');
    Route::post('requester/requests/{requestId}/proof',[I12::class,'upload'])->whereUlid('requestId');
    Route::post('finance/reviewer/requests/{requestId}/verify',[I12::class,'reviewProof'])->whereUlid('requestId');
    Route::get('requests/{requestId}/proof/{proofId}',[I12::class,'proof'])->whereUlid('requestId')->whereUlid('proofId');
    Route::get('requests/{requestId}/realization-documents/{documentId}',[I12::class,'realizationDocument'])
        ->whereUlid('requestId')->whereUlid('documentId');
});

// ERP-PD-FIX-V1-I12: add read-only PRv2 lines to Purchasing modal.
// This route inherits /api/v1 auth:sanctum, outlet scope and timezone.
// The controller still re-checks document Matrix/Spatie/PT permission.
Route::get('purchasing-v2/erp-pd/i12/records/{id}/lines', I12Lines::class)
    ->whereUlid('id')->name('purchasing-v2.erp-pd-i12.lines');
