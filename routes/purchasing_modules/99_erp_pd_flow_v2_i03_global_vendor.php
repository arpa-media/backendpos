<?php

declare(strict_types=1);

// Automatically loaded by PurchasingRouteServiceProvider.
// Every route is behind Sanctum + an independent User Management Matrix action.
use App\Http\Controllers\Api\V1\PurchasingV2\ErpPdFlowV2I03VendorController as Vendor;
use Illuminate\Support\Facades\Route;

// Dedicated PRv2 vendor endpoint. The legacy Accounts Payable vendor route
// /api/v1/purchasing/vendors in 07_invoice_ar_ap.php MUST remain unchanged.
Route::prefix('api/v1/purchasing-v2/i03-vendors')
    ->middleware(['api', 'auth:sanctum'])
    ->group(static function (): void {
        Route::get('/', [Vendor::class, 'index'])
            ->middleware('permission_or_snapshot:purchasing.vendor.view')
            ->name('erp-pd-flow-v2.i03.vendors.index');
        Route::get('/{vendorId}', [Vendor::class, 'show'])
            ->whereUlid('vendorId')
            ->middleware('permission_or_snapshot:purchasing.vendor.view')
            ->name('erp-pd-flow-v2.i03.vendors.show');
        Route::post('/', [Vendor::class, 'store'])
            ->middleware('permission_or_snapshot:purchasing.vendor.create')
            ->name('erp-pd-flow-v2.i03.vendors.store');
        Route::patch('/{vendorId}', [Vendor::class, 'update'])
            ->whereUlid('vendorId')
            ->middleware('permission_or_snapshot:purchasing.vendor.update')
            ->name('erp-pd-flow-v2.i03.vendors.update');
        Route::delete('/{vendorId}', [Vendor::class, 'archive'])
            ->whereUlid('vendorId')
            ->middleware('permission_or_snapshot:purchasing.vendor.delete')
            ->name('erp-pd-flow-v2.i03.vendors.archive');
        Route::post('/{vendorId}/restore', [Vendor::class, 'restore'])
            ->whereUlid('vendorId')
            ->middleware('permission_or_snapshot:purchasing.vendor.delete')
            ->name('erp-pd-flow-v2.i03.vendors.restore');
    });
