<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Finance\ErpPdFlowV2I12Hf04CrossCodeApprovalController;
use Illuminate\Support\Facades\Route;

// Independent cross-code approval register; does not register or override an I10 posting route.
Route::prefix('api/v1/finance/erp-pd-v2-i12-hf04')
    ->middleware(['api','auth:sanctum','outlet_scope'])
    ->group(static function():void {
        Route::get('/cross-code',[ErpPdFlowV2I12Hf04CrossCodeApprovalController::class,'index'])
            ->middleware('permission_or_snapshot:finance.purchasing_posting.view');
        Route::post('/cross-code/propose',[ErpPdFlowV2I12Hf04CrossCodeApprovalController::class,'propose'])
            ->middleware(['permission_or_snapshot:finance.purchasing_posting.view',
                'permission_or_snapshot:finance.purchasing_posting.update',
                'permission_or_snapshot:finance.coa.update']);
        Route::post('/cross-code/decide',[ErpPdFlowV2I12Hf04CrossCodeApprovalController::class,'decide'])
            ->middleware(['permission_or_snapshot:finance.purchasing_posting.view',
                'permission_or_snapshot:finance.purchasing_posting.manage_mapping',
                'permission_or_snapshot:finance.coa.update']);
    });
