<?php

use App\Http\Controllers\Api\V1\OutletShopping\OutletShoppingReceivingController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/stock-inventory/receiving-shopping')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->name('stock-inventory.receiving-shopping.')
    ->group(function (): void {
        Route::get('/', [OutletShoppingReceivingController::class, 'index'])
            ->middleware('permission_or_snapshot:outlet_shopping.receiving.view')->name('index');
        Route::get('/{poId}', [OutletShoppingReceivingController::class, 'show'])
            ->middleware('permission_or_snapshot:outlet_shopping.receiving.view')->name('show');
        Route::post('/{poId}/start', [OutletShoppingReceivingController::class, 'start'])
            ->middleware('permission_or_snapshot:outlet_shopping.receiving.manage')->name('start');
        Route::put('/{poId}/prices', [OutletShoppingReceivingController::class, 'prices'])
            ->middleware('permission_or_snapshot:outlet_shopping.receiving.manage')->name('prices');
        Route::post('/{poId}/invoice', [OutletShoppingReceivingController::class, 'invoice'])
            ->middleware('permission_or_snapshot:outlet_shopping.receiving.manage')->name('invoice');
        Route::get('/{poId}/invoice/{invoiceId}', [OutletShoppingReceivingController::class, 'invoiceDownload'])
            ->middleware('permission_or_snapshot:outlet_shopping.receiving.view')->name('invoice-download');
        Route::post('/{poId}/prepare', [OutletShoppingReceivingController::class, 'prepare'])
            ->middleware('permission_or_snapshot:outlet_shopping.receiving.manage')->name('prepare');
        Route::post('/{poId}/proofs', [OutletShoppingReceivingController::class, 'proof'])
            ->middleware('permission_or_snapshot:outlet_shopping.receiving.manage')->name('proof');
        Route::get('/{poId}/proofs/{proofId}', [OutletShoppingReceivingController::class, 'proofDownload'])
            ->middleware('permission_or_snapshot:outlet_shopping.receiving.view')->name('proof-download');
        Route::post('/{poId}/partial', [OutletShoppingReceivingController::class, 'partial'])
            ->middleware('permission_or_snapshot:outlet_shopping.receiving.manage')->name('partial');
        Route::post('/{poId}/confirm', [OutletShoppingReceivingController::class, 'confirm'])
            ->middleware('permission_or_snapshot:outlet_shopping.receiving.confirm')->name('confirm');
    });
