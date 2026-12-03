<?php

use App\Http\Controllers\Api\V1\OutletShopping\OutletShoppingSupplierRecapController;
use Illuminate\Support\Facades\Route;

// Autoloaded by StockInventoryRouteServiceProvider; independent of I20's api.php.
Route::prefix('api/v1/outlet-shopping/supplier-recap')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->name('outlet-shopping.supplier-recap.')
    ->group(function (): void {
        Route::get('/', [OutletShoppingSupplierRecapController::class, 'index'])
            ->middleware('permission_or_snapshot:outlet_shopping.supplier_recap.view')->name('index');
        Route::get('/export', [OutletShoppingSupplierRecapController::class, 'export'])
            ->middleware([
                'permission_or_snapshot:outlet_shopping.supplier_recap.view',
                'permission_or_snapshot:outlet_shopping.supplier_recap.export',
            ])->name('export');
    });
