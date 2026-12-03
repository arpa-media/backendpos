<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\PurchasingV2\ErpPdFlowV2I10FollowupController as I10;
use Illuminate\Support\Facades\Route;

// Additive I10 routes. Service enforces requester ownership and scoped Finance Matrix.
Route::prefix('api/v1/purchasing-v2/i10-followup')
    ->middleware(['api','auth:sanctum'])
    ->group(static function():void {
        Route::get('/requests/{requestId}',[I10::class,'show'])->whereUlid('requestId')
            ->name('erp-pd-flow-v2.i10.show');
        Route::post('/requests/{requestId}/bank',[I10::class,'saveBank'])->whereUlid('requestId')
            ->name('erp-pd-flow-v2.i10.bank.save');
        Route::post('/requests/{requestId}/bank/verify',[I10::class,'verifyBank'])->whereUlid('requestId')
            ->name('erp-pd-flow-v2.i10.bank.verify');
        Route::post('/requests/{requestId}/correction',[I10::class,'respondCorrection'])->whereUlid('requestId')
            ->name('erp-pd-flow-v2.i10.correction');
        Route::get('/requests/{requestId}/corrections/{responseId}/proof',[I10::class,'proof'])
            ->whereUlid('requestId')->whereUlid('responseId')
            ->name('erp-pd-flow-v2.i10.correction.proof');
    });
