<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\PurchasingV2\ErpPdFlowV2I11FinalController as I11;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/purchasing-v2/i11-final')
    ->middleware(['api','auth:sanctum'])->group(static function():void {
        Route::get('/{role}/queue',[I11::class,'queue'])->whereIn('role',['reviewer','approver'])
            ->name('erp-pd-flow-v2.i11.queue');
        Route::get('/{role}/requests/{requestId}',[I11::class,'show'])
            ->whereIn('role',['reviewer','approver'])->whereUlid('requestId')
            ->name('erp-pd-flow-v2.i11.show');
        Route::post('/requests/{requestId}/prepare',[I11::class,'prepare'])->whereUlid('requestId')
            ->name('erp-pd-flow-v2.i11.prepare');
        Route::post('/requests/{requestId}/review',[I11::class,'review'])->whereUlid('requestId')
            ->name('erp-pd-flow-v2.i11.review');
        Route::post('/requests/{requestId}/decide',[I11::class,'decide'])->whereUlid('requestId')
            ->name('erp-pd-flow-v2.i11.decide');
    });
