<?php

use App\Http\Controllers\Api\V1\OutletShopping\OutletShoppingDocumentController;
use Illuminate\Support\Facades\Route;

// Auto-loaded by StockInventoryRouteServiceProvider; existing POS and Purchasing routes stay unchanged.
Route::prefix('api/v1/outlet-shopping/purchase-orders')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->name('outlet-shopping.purchase-orders.')
    ->group(function (): void {
        Route::get('/', [OutletShoppingDocumentController::class, 'index'])
            ->middleware('permission_or_snapshot:outlet_shopping.po.view')->name('index');
        Route::post('/generate/{requestId}', [OutletShoppingDocumentController::class, 'ensure'])
            ->middleware('permission_or_snapshot:outlet_shopping.po.manage')->name('generate');
        Route::get('/request/{requestId}', [OutletShoppingDocumentController::class, 'requestDocuments'])
            ->middleware('permission_or_snapshot:outlet_shopping.po.view')->name('request-documents');
        Route::get('/request/{requestId}/document', [OutletShoppingDocumentController::class, 'requestDocument'])
            ->middleware('permission_or_snapshot:outlet_shopping.po.view')->name('request-document');
        Route::get('/{id}/document', [OutletShoppingDocumentController::class, 'document'])
            ->middleware('permission_or_snapshot:outlet_shopping.po.view')->name('document');
        Route::patch('/{id}/message', [OutletShoppingDocumentController::class, 'updateMessage'])
            ->middleware('permission_or_snapshot:outlet_shopping.po.manage')->name('message');
        Route::post('/{id}/whatsapp-opened', [OutletShoppingDocumentController::class, 'whatsappOpened'])
            ->middleware('permission_or_snapshot:outlet_shopping.po.manage')->name('whatsapp-opened');
        Route::get('/{id}', [OutletShoppingDocumentController::class, 'show'])
            ->middleware('permission_or_snapshot:outlet_shopping.po.view')->name('show');
    });
