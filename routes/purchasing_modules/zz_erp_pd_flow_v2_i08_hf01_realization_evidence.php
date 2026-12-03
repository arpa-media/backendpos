<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\PurchasingV2\ErpPdFlowV2I08Hf01RealizationEvidenceController as Evidence;
use Illuminate\Support\Facades\Route;

// Additive, GET only. Reuses existing PRv2 Matrix and exact V8/Finance View gates.
Route::prefix('api/v1/purchasing-v2/i08-hf01/records')
    ->middleware(['api', 'auth:sanctum'])
    ->group(static function (): void {
        Route::get('{requestId}/realization-documents', [Evidence::class, 'index'])
            ->whereUlid('requestId')->name('erp-pd-flow-v2.i08-hf01.evidence.index');
        Route::get('{requestId}/realization-documents/{documentId}/content', [Evidence::class, 'content'])
            ->whereUlid('requestId')->whereUlid('documentId')
            ->name('erp-pd-flow-v2.i08-hf01.evidence.content');
    });
