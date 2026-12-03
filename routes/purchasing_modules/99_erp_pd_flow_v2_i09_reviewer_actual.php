<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\PurchasingV2\ErpPdFlowV2I09ReviewController as I09;
use Illuminate\Support\Facades\Route;

// Additive route module loaded by PurchasingRouteServiceProvider. Server-side
// Matrix+Spatie+PT/outlet gates are enforced by ErpPdFlowV2I09ReviewService.
Route::prefix('api/v1/purchasing-v2/i09-review')
    ->middleware(['api','auth:sanctum'])
    ->group(static function (): void {
        Route::get('/requests/{requestId}',[I09::class,'show'])
            ->whereUlid('requestId')->name('erp-pd-flow-v2.i09.review.show');
        Route::post('/requests/{requestId}',[I09::class,'save'])
            ->whereUlid('requestId')->name('erp-pd-flow-v2.i09.review.save');
    });
