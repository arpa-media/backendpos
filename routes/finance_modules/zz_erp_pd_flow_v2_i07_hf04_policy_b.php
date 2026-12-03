<?php

use App\Http\Controllers\Api\V1\Finance\ErpPdFlowV2I07Hf04PolicyBController;
use Illuminate\Support\Facades\Route;

// Additive, independent of I07-HF01 endpoints. Auth, scoped I25 document lookup
// and separate read/write Access Matrix permissions are mandatory.
Route::prefix('api/v1/finance/erp-pd-v2-i07-hf04')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope'])
    ->group(function (): void {
        Route::get('/preview', [ErpPdFlowV2I07Hf04PolicyBController::class, 'preview'])
            ->middleware('permission_or_snapshot:finance.purchasing_posting.view');
        Route::post('/mapping', [ErpPdFlowV2I07Hf04PolicyBController::class, 'saveMap'])
            ->middleware(['permission_or_snapshot:finance.purchasing_posting.view',
                'permission_or_snapshot:finance.purchasing_posting.update',
                'permission_or_snapshot:finance.coa.update']);
    });
