<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Finance\ErpPdFlowV2I12Hf04Hf02CoaOptionsController;
use Illuminate\Support\Facades\Route;

Route::get('api/v1/finance/erp-pd-v2-i12-hf04-hf02/coa-options',
    [ErpPdFlowV2I12Hf04Hf02CoaOptionsController::class,'index'])
    ->middleware(['api','auth:sanctum','outlet_scope',
        'permission_or_snapshot:finance.purchasing_posting.view']);
