<?php

use App\Http\Controllers\Api\V1\OutletShopping\OutletShoppingOrderRecapController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/outlet-shopping/order-recap')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->name('outlet-shopping.order-recap.')
    ->group(function (): void {
        Route::get('/', [OutletShoppingOrderRecapController::class, 'index'])
            ->middleware('permission_or_snapshot:outlet_shopping.recap.view')->name('index');
        Route::get('/export', [OutletShoppingOrderRecapController::class, 'export'])
            ->middleware(['permission_or_snapshot:outlet_shopping.recap.view',
                'permission_or_snapshot:outlet_shopping.recap.export'])->name('export');
    });
