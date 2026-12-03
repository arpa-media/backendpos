<?php

use App\Http\Controllers\Api\V1\OutletShopping\OutletShoppingSupplierChangeController;
use Illuminate\Support\Facades\Route;

// Existing PO Update permission in Access Matrix authorizes this action.
// Route names and paths are additive; Android POS remains unaffected.
Route::prefix('api/v1/outlet-shopping/purchase-orders')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->name('outlet-shopping.change-supplier.')
    ->group(function (): void {
        Route::get('/{id}/replacement-suppliers', [OutletShoppingSupplierChangeController::class, 'options'])
            ->middleware('permission_or_snapshot:outlet_shopping.po.manage')->name('options');
        Route::post('/{id}/change-supplier', [OutletShoppingSupplierChangeController::class, 'change'])
            ->middleware('permission_or_snapshot:outlet_shopping.po.manage')->name('save');
    });
