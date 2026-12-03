<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\PurchasingV2\FundRequestV2I17Controller as I17;
use App\Http\Controllers\Api\V1\PurchasingV2\ErpPdFixV1I06PurchasingBridgeController as I06Bridge;
use Illuminate\Support\Facades\Route;

// Must be included under existing /api/v1 auth:sanctum; never public.
Route::prefix('purchasing-v2/i17/monitor')->group(function():void {
    Route::get('records',[I17::class,'index']);
    Route::get('records/{id}',[I17::class,'detail'])->whereUlid('id');
    Route::get('report.pdf',[I17::class,'report']);
    Route::get('records/{id}/{type}.pdf',[I17::class,'document'])->whereUlid('id')->whereIn('type',['pr','po','gr']);
});

// ERP-PD-FIX I06: independent read-only Purchasing bridge. Kept inside the
// existing auth:sanctum/outlet_scope group that requires this file. No POST.
Route::prefix('purchasing-v2/erp-pd/i06/bridge')->group(function (): void {
    Route::get('records', [I06Bridge::class, 'index'])->name('purchasing-v2.erp-pd-i06.bridge.index');
    // ERP_RA_V1_I19C_R01: same auth:sanctum route group, GET-only + Matrix per PR.
    Route::get('attention', [I06Bridge::class, 'attention'])->name('purchasing-v2.erp-pd-i06.bridge.attention');
    Route::get('records/{id}', [I06Bridge::class, 'show'])->whereUlid('id')
        ->name('purchasing-v2.erp-pd-i06.bridge.show');
});
