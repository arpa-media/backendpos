<?php

use App\Http\Controllers\Api\V1\OutletShopping\OutletShoppingApprovalController;
use Illuminate\Support\Facades\Route;

// Auto-loaded by StockInventoryRouteServiceProvider; preserve pre-I04 routes.
Route::prefix('api/v1/outlet-shopping/outlet-requests')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->name('outlet-shopping.outlet-requests.')
    ->group(function (): void {
        Route::get('/', [OutletShoppingApprovalController::class, 'index'])
            ->middleware('permission_or_snapshot:outlet_shopping.approval.view')->name('index');
        Route::get('/suppliers', [OutletShoppingApprovalController::class, 'supplierOptions'])
            ->middleware('permission_or_snapshot:outlet_shopping.approval.view')->name('suppliers');
        Route::get('/{id}', [OutletShoppingApprovalController::class, 'show'])
            ->middleware('permission_or_snapshot:outlet_shopping.approval.view')->name('show');
        Route::post('/{id}/approve', [OutletShoppingApprovalController::class, 'approve'])
            ->middleware('permission_or_snapshot:outlet_shopping.approval.approve')->name('approve');
        Route::post('/{id}/reject', [OutletShoppingApprovalController::class, 'reject'])
            ->middleware('permission_or_snapshot:outlet_shopping.approval.reject')->name('reject');
    });
