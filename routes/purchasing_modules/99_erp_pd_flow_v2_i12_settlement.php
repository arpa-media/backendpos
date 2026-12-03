<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\PurchasingV2\ErpPdFlowV2I12SettlementController as I12;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/purchasing-v2/i12-settlement')
    ->middleware(['api','auth:sanctum'])->group(static function():void {
        Route::get('/requests/{requestId}',[I12::class,'show'])->whereUlid('requestId')
            ->name('erp-pd-flow-v2.i12.show');
        Route::get('/requests/{requestId}/receipt.pdf',[I12::class,'receipt'])->whereUlid('requestId')
            ->name('erp-pd-flow-v2.i12.receipt.pdf');
        Route::post('/requests/{requestId}/complete',[I12::class,'complete'])->whereUlid('requestId')
            ->name('erp-pd-flow-v2.i12.complete');
        Route::post('/requests/{requestId}/stage-gp-drafts',[I12::class,'stageGpDrafts'])->whereUlid('requestId')
            ->name('erp-pd-flow-v2.i12.stage-gp-drafts');
    });
