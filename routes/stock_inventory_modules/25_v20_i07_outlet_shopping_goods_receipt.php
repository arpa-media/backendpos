<?php

use App\Http\Controllers\Api\V1\OutletShopping\OutletShoppingGoodsReceiptController;
use Illuminate\Support\Facades\Route;

// New routes only. The legacy warehouse receiving endpoints remain unchanged.
Route::prefix('api/v1/outlet-shopping/goods-receipts')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->name('outlet-shopping.goods-receipts.')
    ->group(function (): void {
        Route::get('/', [OutletShoppingGoodsReceiptController::class, 'index'])
            ->middleware('permission_or_snapshot:outlet_shopping.gr.view')->name('index');
        Route::get('/{id}', [OutletShoppingGoodsReceiptController::class, 'show'])
            ->middleware('permission_or_snapshot:outlet_shopping.gr.view')->name('show');
        Route::get('/{id}/invoices/{invoiceId}', [OutletShoppingGoodsReceiptController::class, 'invoiceDownload'])
            ->middleware('permission_or_snapshot:outlet_shopping.gr.view')->name('invoice-download');
        Route::post('/{id}/items/{itemId}/evidence', [OutletShoppingGoodsReceiptController::class, 'evidence'])
            ->middleware('permission_or_snapshot:outlet_shopping.gr.receive')->name('evidence');
        Route::get('/{id}/evidences/{evidenceId}', [OutletShoppingGoodsReceiptController::class, 'downloadEvidence'])
            ->middleware('permission_or_snapshot:outlet_shopping.gr.view')->name('evidence-download');
        Route::post('/{id}/receive', [OutletShoppingGoodsReceiptController::class, 'receive'])
            ->middleware('permission_or_snapshot:outlet_shopping.gr.receive')->name('receive-partial');
        Route::post('/{id}/close', [OutletShoppingGoodsReceiptController::class, 'close'])
            ->middleware('permission_or_snapshot:outlet_shopping.gr.complete')->name('close');
    });
