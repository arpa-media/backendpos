<?php

use App\Http\Controllers\Api\V1\OutletShopping\OutletShoppingFinancePostingController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/outlet-shopping/finance-posting')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->name('outlet-shopping.finance-posting.')
    ->group(function (): void {
        Route::get('/', [OutletShoppingFinancePostingController::class, 'index'])
            ->middleware('permission_or_snapshot:outlet_shopping.finance.view')->name('index');
        Route::get('/options', [OutletShoppingFinancePostingController::class, 'options'])
            ->middleware('permission_or_snapshot:outlet_shopping.finance.view')->name('options');
        Route::post('/mapping', [OutletShoppingFinancePostingController::class, 'mapping'])
            ->middleware('permission_or_snapshot:outlet_shopping.finance.manage')->name('mapping');
        Route::post('/{kind}/{id}/retry', [OutletShoppingFinancePostingController::class, 'retry'])
            ->whereIn('kind', ['PO', 'GR'])
            ->middleware('permission_or_snapshot:outlet_shopping.finance.retry')->name('retry');
        Route::post('/{kind}/{id}/reverse', [OutletShoppingFinancePostingController::class, 'reverse'])
            ->whereIn('kind', ['PO', 'GR'])
            ->middleware('permission_or_snapshot:outlet_shopping.finance.reverse')->name('reverse');
    });
