<?php

use App\Http\Controllers\Api\V1\OutletShopping\OutletShoppingApSettlementController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/outlet-shopping/finance-settlement')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->name('outlet-shopping.finance-settlement.')
    ->group(function (): void {
        Route::get('/', [OutletShoppingApSettlementController::class, 'overview'])
            ->middleware('permission_or_snapshot:outlet_shopping.finance.view')->name('overview');
        Route::post('/po/{poId}/payments', [OutletShoppingApSettlementController::class, 'settle'])
            ->middleware('permission_or_snapshot:outlet_shopping.finance.manage')->name('settle');
        Route::get('/payments/{paymentId}/proof', [OutletShoppingApSettlementController::class, 'proof'])
            ->middleware('permission_or_snapshot:outlet_shopping.finance.view')->name('proof');
        Route::post('/payments/{paymentId}/reverse', [OutletShoppingApSettlementController::class, 'reverse'])
            ->middleware('permission_or_snapshot:outlet_shopping.finance.reverse')->name('reverse');
    });
