<?php

use App\Http\Controllers\Api\V1\OutletShopping\OutletShoppingSupplierController;
use Illuminate\Support\Facades\Route;

// Module auto-loaded by StockInventoryRouteServiceProvider; no legacy route mutation.
Route::prefix('api/v1/outlet-shopping/suppliers')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->name('outlet-shopping.suppliers.')
    ->group(function (): void {
        Route::get('/', [OutletShoppingSupplierController::class, 'index'])
            ->middleware('permission_or_snapshot:outlet_shopping.supplier.view')->name('index');
        Route::get('/options', [OutletShoppingSupplierController::class, 'options'])
            ->middleware('permission_or_snapshot:outlet_shopping.supplier.view')->name('options');
        Route::post('/', [OutletShoppingSupplierController::class, 'store'])
            ->middleware('permission_or_snapshot:outlet_shopping.supplier.create')->name('store');
        Route::post('/{id}/deactivate', [OutletShoppingSupplierController::class, 'deactivate'])
            ->middleware('permission_or_snapshot:outlet_shopping.supplier.deactivate')->name('deactivate');
        Route::post('/{id}/reactivate', [OutletShoppingSupplierController::class, 'reactivate'])
            ->middleware('permission_or_snapshot:outlet_shopping.supplier.update')->name('reactivate');
        Route::delete('/{id}', [OutletShoppingSupplierController::class, 'deactivate'])
            ->middleware('permission_or_snapshot:outlet_shopping.supplier.deactivate')->name('destroy-soft');
        Route::get('/{id}', [OutletShoppingSupplierController::class, 'show'])
            ->middleware('permission_or_snapshot:outlet_shopping.supplier.view')->name('show');
        Route::put('/{id}', [OutletShoppingSupplierController::class, 'update'])
            ->middleware('permission_or_snapshot:outlet_shopping.supplier.update')->name('update');
    });
