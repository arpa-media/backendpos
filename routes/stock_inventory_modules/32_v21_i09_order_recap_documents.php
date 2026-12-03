<?php

use App\Http\Controllers\Api\V1\OutletShopping\OutletShoppingRecapDocumentController;
use Illuminate\Support\Facades\Route;

// Read-only dossier: Rekap View is sufficient, without requiring Purchasing PO Manage.
Route::prefix('api/v1/outlet-shopping/order-recap')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->name('outlet-shopping.recap-docs.')
    ->group(function (): void {
        Route::get('/sources', [OutletShoppingRecapDocumentController::class, 'sources'])
            ->middleware('permission_or_snapshot:outlet_shopping.recap.view')->name('sources');
        Route::get('/purchase-orders/{poId}', [OutletShoppingRecapDocumentController::class, 'show'])
            ->middleware('permission_or_snapshot:outlet_shopping.recap.view')->name('show');
        Route::get('/purchase-orders/{poId}/documents/{kind}', [OutletShoppingRecapDocumentController::class, 'preview'])
            ->middleware('permission_or_snapshot:outlet_shopping.recap.view')->name('preview');
        Route::get('/purchase-orders/{poId}/attachments/{kind}/{fileId}', [OutletShoppingRecapDocumentController::class, 'attachment'])
            ->middleware('permission_or_snapshot:outlet_shopping.recap.view')->name('attachment');
    });
