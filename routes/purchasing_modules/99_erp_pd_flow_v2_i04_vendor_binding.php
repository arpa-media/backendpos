<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\PurchasingV2\ErpPdFlowV2I04VendorBindingController as VendorBinding;
use Illuminate\Support\Facades\Route;

// I04 adds no menu or global permission: I05 requester + I07 reviewer exact-scope
// gates are enforced inside the service. I03 Create Vendor Matrix is rechecked.
Route::prefix('api/v1/purchasing-v2/i04-vendor')
    ->middleware(['api', 'auth:sanctum'])
    ->group(static function (): void {
        Route::get('/requester/{slug}/requests/{requestId}', [VendorBinding::class, 'requesterShow'])
            ->whereUlid('requestId')->name('erp-pd-flow-v2.i04.requester.show');
        Route::put('/requester/{slug}/requests/{requestId}', [VendorBinding::class, 'requesterSave'])
            ->whereUlid('requestId')->name('erp-pd-flow-v2.i04.requester.save');
        Route::get('/review/requests/{requestId}', [VendorBinding::class, 'reviewerShow'])
            ->whereUlid('requestId')->name('erp-pd-flow-v2.i04.reviewer.show');
        Route::get('/review/requests/{requestId}/vendors', [VendorBinding::class, 'reviewerVendors'])
            ->whereUlid('requestId')->name('erp-pd-flow-v2.i04.reviewer.vendors');
        Route::post('/review/requests/{requestId}/resolve', [VendorBinding::class, 'reviewerResolve'])
            ->whereUlid('requestId')->name('erp-pd-flow-v2.i04.reviewer.resolve');
    });
