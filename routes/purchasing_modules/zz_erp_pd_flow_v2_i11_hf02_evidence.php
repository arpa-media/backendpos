<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\PurchasingV2\ErpPdFlowV2I11Hf02EvidenceController as Evidence;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/purchasing-v2/i11-hf02')
    ->middleware(['api', 'auth:sanctum'])->group(static function (): void {
        Route::get('/{role}/requests/{requestId}/evidence', [Evidence::class, 'index'])
            ->whereIn('role', ['reviewer', 'approver', 'tax_approver'])->whereUlid('requestId')
            ->name('erp-pd-flow-v2.i11-hf02.evidence');
        Route::get('/{role}/requests/{requestId}/evidence/{fileId}', [Evidence::class, 'content'])
            ->whereIn('role', ['reviewer', 'approver', 'tax_approver'])->whereUlid('requestId')->whereUlid('fileId')
            ->name('erp-pd-flow-v2.i11-hf02.evidence.content');
    });
