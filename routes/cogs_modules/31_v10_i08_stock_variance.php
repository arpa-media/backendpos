<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Cogs\V10\I08StockVarianceController;
use Illuminate\Support\Facades\Route;

/** ERP V10 I08 new isolated API routes; legacy variance remains untouched. */
Route::prefix('api/v1/cogs/v10/stock-variance')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->group(static function (): void {
        Route::get('outlets', [I08StockVarianceController::class, 'outlets'])
            ->middleware('permission_or_snapshot:v10.cogs.stock_variance.view')->name('cogs.v10.i08.outlets');
        Route::get('opnames', [I08StockVarianceController::class, 'opnames'])
            ->middleware('permission_or_snapshot:v10.cogs.stock_variance.view')->name('cogs.v10.i08.opnames');
        Route::get('preview', [I08StockVarianceController::class, 'preview'])
            ->middleware('permission_or_snapshot:v10.cogs.stock_variance.view')->name('cogs.v10.i08.preview');
        Route::post('spoil-evidences', [I08StockVarianceController::class, 'registerSpoil'])
            ->middleware('permission_or_snapshot:v10.cogs.stock_variance.create')->name('cogs.v10.i08.spoil.create');
        Route::post('spoil-evidences/{evidenceId}/cancel', [I08StockVarianceController::class, 'cancelSpoil'])
            ->middleware('permission_or_snapshot:v10.cogs.stock_variance.delete')->name('cogs.v10.i08.spoil.cancel');
    });
