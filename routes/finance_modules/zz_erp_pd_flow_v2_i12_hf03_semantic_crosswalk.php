<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Finance\ErpPdFlowV2I12Hf03SemanticCrosswalkController;
use Illuminate\Support\Facades\Route;

// Existing Finance Purchasing Posting view permission; no menu/permission/POST route.
Route::prefix('api/v1/finance/erp-pd-v2-i12-hf03')
    ->middleware(['api','auth:sanctum','outlet_scope'])
    ->group(static function():void {
        Route::get('/semantic-crosswalk',[ErpPdFlowV2I12Hf03SemanticCrosswalkController::class,'index'])
            ->middleware('permission_or_snapshot:finance.purchasing_posting.view');
    });
