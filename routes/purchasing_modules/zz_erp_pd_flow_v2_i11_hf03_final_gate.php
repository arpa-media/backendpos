<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\PurchasingV2\ErpPdFlowV2I11Hf03GateAuditController as I11Hf03;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/purchasing-v2/i11-hf03')->middleware(['api', 'auth:sanctum'])
    ->group(static function (): void {
        Route::get('/{role}/requests/{requestId}/final-gates', [I11Hf03::class, 'show'])
            ->whereIn('role', ['reviewer', 'approver'])->whereUlid('requestId')
            ->name('erp-pd-flow-v2.i11-hf03.final-gates');
    });
