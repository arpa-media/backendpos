<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\PurchasingV2\FundRequestV2SotI09Controller as SOTI09;
use Illuminate\Support\Facades\Route;

// Loaded inside the pre-existing /api/v1 auth:sanctum and outlet_scope group.
Route::prefix('purchasing-v2/sot-i09/{chamberSlug}')
    ->where(['chamberSlug' => '[a-z-]+'])
    ->group(function (): void {
        Route::get('records', [SOTI09::class, 'index'])->name('purchasing-v2.sot-i09.records');
        Route::get('records/{id}', [SOTI09::class, 'show'])->whereUlid('id')->name('purchasing-v2.sot-i09.show');
        Route::get('records/{id}/{type}.pdf', [SOTI09::class, 'document'])
            ->whereUlid('id')->whereIn('type', ['pr','po','gr'])->name('purchasing-v2.sot-i09.document');
    });

// ERP V8 I06: read-only monitor, inside the SAME auth:sanctum / outlet_scope group.
Route::prefix('purchasing-v2/v8/i06/monitor')->group(function (): void {
    Route::get('records', [\App\Http\Controllers\Api\V1\PurchasingV2\ErpV8I06MonitorController::class, 'index']);
    Route::get('records/{id}', [\App\Http\Controllers\Api\V1\PurchasingV2\ErpV8I06MonitorController::class, 'show'])->whereUlid('id');
    Route::get('records/{id}/{type}.pdf', [\App\Http\Controllers\Api\V1\PurchasingV2\ErpV8I06MonitorController::class, 'document'])
        ->whereUlid('id')->whereIn('type', ['pr','po','gr']);
});
