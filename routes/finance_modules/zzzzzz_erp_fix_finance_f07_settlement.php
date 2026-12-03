<?php

use App\Http\Controllers\Api\V1\Finance\FinanceF07SettlementController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/finance/settlements/f07')->middleware(['api', 'auth:sanctum'])
    ->group(function (): void {
        Route::get('/sources', [FinanceF07SettlementController::class, 'sources'])
            ->middleware('permission_or_snapshot:finance.settlement.view');
        Route::get('/batches', [FinanceF07SettlementController::class, 'batches'])
            ->middleware('permission_or_snapshot:finance.settlement.view');
        Route::get('/batches/{id}', [FinanceF07SettlementController::class, 'show'])
            ->middleware('permission_or_snapshot:finance.settlement.view');
        Route::get('/batches/{id}/attachment', [FinanceF07SettlementController::class, 'download'])
            ->middleware('permission_or_snapshot:finance.settlement.view');
        Route::post('/preview', [FinanceF07SettlementController::class, 'preview'])
            ->middleware('permission_or_snapshot:finance.settlement.create');
        Route::post('/stage', [FinanceF07SettlementController::class, 'stage'])
            ->middleware('permission_or_snapshot:finance.settlement.create');
    });
