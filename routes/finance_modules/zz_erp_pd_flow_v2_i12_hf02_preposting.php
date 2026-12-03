<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Finance\ErpPdFlowV2I12Hf02PrepostingController;
use Illuminate\Support\Facades\Route;

// READ ONLY. Reuses Finance Purchasing Posting + I25 PT/Outlet authorization;
// never creates a POST route, menu, new permission or accounting mutation.
Route::prefix('api/v1/finance/erp-pd-v2-i12-hf02')
    ->middleware(['api','auth:sanctum','outlet_scope'])
    ->group(static function():void{
        Route::get('/preflight',[ErpPdFlowV2I12Hf02PrepostingController::class,'preview'])
            ->middleware('permission_or_snapshot:finance.purchasing_posting.view');
    });
