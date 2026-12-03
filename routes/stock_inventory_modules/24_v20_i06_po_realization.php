<?php

use App\Http\Controllers\Api\V1\OutletShopping\OutletShoppingPoExecutionController;
use Illuminate\Support\Facades\Route;

// Auto-loaded alongside I05. Additive routes; no POS Android endpoint changes.
Route::prefix('api/v1/outlet-shopping/purchase-orders')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->name('outlet-shopping.po-execution.')
    ->group(function (): void {
        Route::get('/{id}/execution', [OutletShoppingPoExecutionController::class, 'detail'])
            ->middleware('permission_or_snapshot:outlet_shopping.po.view')->name('detail');
        Route::post('/{id}/approve', [OutletShoppingPoExecutionController::class, 'approve'])
            ->middleware('permission_or_snapshot:outlet_shopping.po.approve')->name('approve');
        Route::post('/{id}/realization/start', [OutletShoppingPoExecutionController::class, 'start'])
            ->middleware('permission_or_snapshot:outlet_shopping.po.manage')->name('start');
        Route::patch('/{id}/realization/prices', [OutletShoppingPoExecutionController::class, 'prices'])
            ->middleware('permission_or_snapshot:outlet_shopping.po.manage')->name('prices');
        Route::post('/{id}/invoices', [OutletShoppingPoExecutionController::class, 'uploadInvoice'])
            ->middleware('permission_or_snapshot:outlet_shopping.po.manage')->name('upload-invoice');
        Route::get('/{id}/invoices/{invoiceId}', [OutletShoppingPoExecutionController::class, 'invoice'])
            ->middleware('permission_or_snapshot:outlet_shopping.po.view')->name('invoice');
        Route::post('/{id}/complete', [OutletShoppingPoExecutionController::class, 'complete'])
            ->middleware('permission_or_snapshot:outlet_shopping.po.complete')->name('complete');
    });
