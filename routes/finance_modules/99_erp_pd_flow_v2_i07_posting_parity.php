<?php

use App\Http\Controllers\Api\V1\Finance\ErpPdFlowV2I07PostingParityController;
use Illuminate\Support\Facades\Route;

// READ-ONLY; never reuses legacy invoice outbox and never grants one menu's
// permission to another. Existing Spatie + User Management Matrix gates apply.
Route::prefix('api/v1/finance/erp-pd-v2-i07')->middleware(['api', 'auth:sanctum'])->group(function (): void {
    Route::get('/purchasing', [ErpPdFlowV2I07PostingParityController::class, 'index'])
        ->middleware('permission_or_snapshot:finance.purchasing_posting.view');
    Route::get('/reconciliation', [ErpPdFlowV2I07PostingParityController::class, 'index'])
        ->middleware('permission_or_snapshot:finance.reconciliation.view');
    Route::get('/general-posting', [ErpPdFlowV2I07PostingParityController::class, 'index'])
        ->middleware('permission_or_snapshot:finance.general_posting.view');
});
