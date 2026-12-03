<?php

use App\Http\Controllers\Api\V1\Finance\ErpPdFixV1I25CommitmentController;
use Illuminate\Support\Facades\Route;

// Every view has its own Access Matrix gate; granting Reconciliation View does
// not silently grant Purchasing Posting or General Posting rights.
Route::prefix('api/v1/finance/erp-pd-i25')->middleware(['api', 'auth:sanctum'])->group(function (): void {
    Route::get('/purchasing-commitments', [ErpPdFixV1I25CommitmentController::class, 'index'])
        ->middleware('permission_or_snapshot:finance.purchasing_posting.view');
    Route::get('/reconciliation-commitments', [ErpPdFixV1I25CommitmentController::class, 'index'])
        ->middleware('permission_or_snapshot:finance.reconciliation.view');
    Route::get('/general-commitments', [ErpPdFixV1I25CommitmentController::class, 'index'])
        ->middleware('permission_or_snapshot:finance.general_posting.view');
});
