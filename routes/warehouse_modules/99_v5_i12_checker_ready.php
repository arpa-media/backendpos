<?php

use App\Http\Controllers\Api\V1\Warehouse\LogisticsV3\WarehouseCheckerReadyV5I12Controller;
use App\Http\Middleware\ResolveWarehouseScope;
use Illuminate\Support\Facades\Route;

// V5-I12: reuse existing Checker Prepare View/Edit permissions in Access Matrix + Spatie.
Route::prefix('api/v1/warehouse/logistics-v3')
    ->middleware(['api', 'auth:sanctum', ResolveWarehouseScope::class])
    ->group(function (): void {
        Route::post('/checker-prepare/{prepareId}/items/{itemId}/ready', [WarehouseCheckerReadyV5I12Controller::class, 'update'])
            ->middleware('permission_or_snapshot:warehouse.fulfillment.task.update')
            ->name('warehouse.v5-i12.checker.item.ready');
    });
