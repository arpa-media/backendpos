<?php

use App\Http\Controllers\Api\V1\Finance\I11SalesReconciliationController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/finance/reconciliations')->middleware(['api', 'auth:sanctum'])
    ->group(function (): void {
        Route::get('/{id}/v11-state', [I11SalesReconciliationController::class, 'state'])
            ->middleware('permission_or_snapshot:finance.reconciliation.view');
        Route::get('/{id}/v11-overhandle', [I11SalesReconciliationController::class, 'overhandleTimeline'])
            ->middleware('permission_or_snapshot:finance.reconciliation.view');
        Route::post('/{id}/v11-preview', [I11SalesReconciliationController::class, 'preview'])
            ->middleware('permission_or_snapshot:finance.reconciliation.view,finance.reconciliation.update');
        Route::post('/{id}/v11-stage', [I11SalesReconciliationController::class, 'stage'])
            ->middleware('permission_or_snapshot:finance.reconciliation.post,finance.reconciliation.update');
    });
