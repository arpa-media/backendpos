<?php

use App\Http\Controllers\Api\V1\OutletShopping\OutletShoppingDocumentChainController;
use Illuminate\Support\Facades\Route;

// Separate read-only archive; all endpoints resolve outlet_scope and validate PO ownership.
Route::prefix('api/v1/outlet-shopping/document-chain')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->name('outlet-shopping.document-chain.')
    ->group(function (): void {
        Route::get('/', [OutletShoppingDocumentChainController::class, 'index'])
            ->middleware('permission_or_snapshot:outlet_shopping.documents.view')->name('index');
        Route::get('/{id}/preview/{kind}', [OutletShoppingDocumentChainController::class, 'preview'])
            ->middleware('permission_or_snapshot:outlet_shopping.documents.view')->name('preview');
        Route::get('/{id}/download/{kind}', [OutletShoppingDocumentChainController::class, 'download'])
            ->middleware(['permission_or_snapshot:outlet_shopping.documents.view',
                'permission_or_snapshot:outlet_shopping.documents.download'])->name('download');
        Route::get('/{id}/attachments/{kind}/{fileId}/preview', [OutletShoppingDocumentChainController::class, 'previewAttachment'])
            ->middleware('permission_or_snapshot:outlet_shopping.documents.view')->name('attachment-preview');
        Route::get('/{id}/attachments/{kind}/{fileId}/download', [OutletShoppingDocumentChainController::class, 'downloadAttachment'])
            ->middleware(['permission_or_snapshot:outlet_shopping.documents.view',
                'permission_or_snapshot:outlet_shopping.documents.download'])->name('attachment-download');
        Route::get('/{id}', [OutletShoppingDocumentChainController::class, 'show'])
            ->middleware('permission_or_snapshot:outlet_shopping.documents.view')->name('show');
    });
