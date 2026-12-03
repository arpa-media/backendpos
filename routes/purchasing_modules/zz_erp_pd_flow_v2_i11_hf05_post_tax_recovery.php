<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\PurchasingV2\ErpPdFlowV2I11Hf05RecoveryController as I11Hf05;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/purchasing-v2/i11-hf05')->middleware(['api', 'auth:sanctum'])
    ->group(static function (): void {
        Route::get('/requests/{requestId}/recovery', [I11Hf05::class, 'preview'])
            ->whereUlid('requestId')->name('erp-pd-flow-v2.i11-hf05.preview');
        Route::post('/requests/{requestId}/recovery/attest', [I11Hf05::class, 'attest'])
            ->whereUlid('requestId')->name('erp-pd-flow-v2.i11-hf05.attest');
    });
