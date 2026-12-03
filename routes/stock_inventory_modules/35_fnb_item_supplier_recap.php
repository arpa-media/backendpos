<?php

use App\Http\Controllers\Api\V1\OutletShopping\OutletShoppingItemSupplierRecapController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/outlet-shopping/item-supplier-recap')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->name('outlet-shopping.item-supplier-recap.')
    ->group(function (): void {
        Route::get('/', [OutletShoppingItemSupplierRecapController::class, 'index'])
            ->middleware('permission_or_snapshot:outlet_shopping.item_supplier_recap.view')->name('index');
        // I10 autocomplete: identical auth + outlet scope + View permission as index.
        Route::get('/options', \App\Http\Controllers\Api\V1\OutletShopping\OutletShoppingItemSupplierRecapOptionsI10Controller::class)
            ->middleware('permission_or_snapshot:outlet_shopping.item_supplier_recap.view')->name('options');
        Route::get('/export', [OutletShoppingItemSupplierRecapController::class, 'export'])
            ->middleware([
                'permission_or_snapshot:outlet_shopping.item_supplier_recap.view',
                'permission_or_snapshot:outlet_shopping.item_supplier_recap.export',
            ])->name('export');
    });
