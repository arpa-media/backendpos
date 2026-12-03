<?php

use App\Http\Controllers\Api\V1\Finance\ErpCoaFinanceV1I11PurchasingAuditController as I11;
use Illuminate\Support\Facades\Route;

// Existing purchasing-posting view permission, no new menu or Spatie grants.
// GET-only; GL writer, mapping writes, stock/GR/PO mutations are out of scope.
Route::prefix('api/v1/finance/v1/i11/purchasing-coa')
    ->middleware(['api', 'auth:sanctum', 'permission_or_snapshot:finance.purchasing_posting.view'])
    ->group(function (): void {
        Route::get('/{domain}/catalog', [I11::class, 'catalog'])
            ->where('domain', 'stock|shopping')->name('finance.coa-finance.v1.i11.catalog');
        Route::get('/{domain}/sources', [I11::class, 'sources'])
            ->where('domain', 'stock|shopping')->name('finance.coa-finance.v1.i11.sources');
        Route::get('/{domain}/events/{eventId}/preview', [I11::class, 'preview'])
            ->where('domain', 'stock|shopping')->name('finance.coa-finance.v1.i11.preview');
    });
