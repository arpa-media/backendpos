<?php

use App\Http\Controllers\Api\V1\OutletShopping\OutletShoppingOrderRecapController;
use Illuminate\Support\Facades\Route;

// I22: autoloaded by StockInventoryRouteServiceProvider. Existing CSV untouched.
// Export requires BOTH existing Rekap Order View and Export permissions.
Route::prefix('api/v1/outlet-shopping/order-recap')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->name('outlet-shopping.order-recap.i22.')
    ->group(function (): void {
        Route::get('/export-xlsx', [OutletShoppingOrderRecapController::class, 'exportXlsx'])
            ->middleware([
                'permission_or_snapshot:outlet_shopping.recap.view',
                'permission_or_snapshot:outlet_shopping.recap.export',
            ])
            ->name('export-xlsx');
    });
