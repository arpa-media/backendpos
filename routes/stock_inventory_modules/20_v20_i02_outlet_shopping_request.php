<?php

use App\Http\Controllers\Api\V1\StockInventory\OutletShoppingRequestController;
use Illuminate\Support\Facades\Route;

// New FnB pipeline: intentionally isolated from request-stock-non-warehouse legacy endpoints.
Route::prefix('api/v1/stock-inventory/outlet-shopping')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->name('stock-inventory.outlet-shopping.')
    ->group(function (): void {
        Route::get('/catalogs', [OutletShoppingRequestController::class, 'catalogs'])
            ->middleware('permission_or_snapshot:outlet_shopping.request.view,outlet_shopping.request.create')
            ->name('catalogs');
        Route::get('/', [OutletShoppingRequestController::class, 'index'])
            ->middleware('permission_or_snapshot:outlet_shopping.request.view')->name('index');
        Route::post('/', [OutletShoppingRequestController::class, 'store'])
            ->middleware('permission_or_snapshot:outlet_shopping.request.create')->name('store');
        // ERP V5 I08: same menu permission; static routes precede /{id}.
        Route::get('/opname-recommendations', [OutletShoppingRequestController::class, 'opnameRecommendations'])
            ->middleware('permission_or_snapshot:outlet_shopping.request.view,outlet_shopping.request.create')->name('opname-recommendations');
        Route::post('/draft-from-opname', [OutletShoppingRequestController::class, 'draftFromOpname'])
            ->middleware('permission_or_snapshot:outlet_shopping.request.create')->name('draft-from-opname');
        Route::post('/{id}/submit', [OutletShoppingRequestController::class, 'submit'])
            ->middleware('permission_or_snapshot:outlet_shopping.request.update')->name('submit');
        Route::get('/{id}', [OutletShoppingRequestController::class, 'show'])
            ->middleware('permission_or_snapshot:outlet_shopping.request.view')->name('show');
        Route::put('/{id}', [OutletShoppingRequestController::class, 'update'])
            ->middleware('permission_or_snapshot:outlet_shopping.request.update')->name('update');
        Route::delete('/{id}', [OutletShoppingRequestController::class, 'destroy'])
            ->middleware('permission_or_snapshot:outlet_shopping.request.delete')->name('destroy');
    });
