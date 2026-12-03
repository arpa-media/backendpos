<?php

use App\Http\Controllers\Api\V1\Finance\ErpPdFlowV2I07Hf04Hf01BridgeRepairController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/finance/erp-pd-v2-i07-hf04-hf01')
    ->middleware(['api','auth:sanctum','outlet_scope'])
    ->group(function (): void {
        Route::get('/bridge-candidates',[ErpPdFlowV2I07Hf04Hf01BridgeRepairController::class,'catalog'])
            ->middleware('permission_or_snapshot:finance.purchasing_posting.view');
        Route::post('/approve-bridge',[ErpPdFlowV2I07Hf04Hf01BridgeRepairController::class,'approve'])
            ->middleware(['permission_or_snapshot:finance.purchasing_posting.view',
                'permission_or_snapshot:finance.purchasing_posting.update',
                'permission_or_snapshot:finance.coa.update']);
    });
