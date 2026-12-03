<?php

use App\Http\Controllers\Api\V1\Warehouse\PurchasingV3\WarehouseStockInV5I11Controller;
use App\Http\Middleware\ResolveWarehouseScope;
use Illuminate\Support\Facades\Route;

// ERP V5 I11: dedicated lightweight read endpoints + audited restart.
// Deliberately outside /purchase-orders/{id} to avoid route shadowing.
Route::prefix('api/v1/warehouse/purchasing-v3/logistic-stock-in')
    ->middleware(['api', 'auth:sanctum', ResolveWarehouseScope::class])
    ->group(function (): void {
        Route::get('/queue', [WarehouseStockInV5I11Controller::class, 'queue'])
            ->middleware('permission_or_snapshot:warehouse.procurement.order.view')
            ->name('warehouse.v5.i11.stock-in.queue');
        Route::get('/{id}', [WarehouseStockInV5I11Controller::class, 'detail'])
            ->middleware('permission_or_snapshot:warehouse.procurement.order.view')
            ->name('warehouse.v5.i11.stock-in.detail');
        Route::post('/{id}/restart', [WarehouseStockInV5I11Controller::class, 'restart'])
            ->middleware('permission_or_snapshot:warehouse.stock_in.approve')
            ->name('warehouse.v5.i11.stock-in.restart');
    });
